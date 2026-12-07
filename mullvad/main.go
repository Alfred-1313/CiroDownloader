package main

import (
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"log"
	"net/http"
	"net/http/httputil"
	"os"
	"strings"
	"sync"
	"time"
)

type gateway struct {
	catalog  catalog
	identity identity
	mu       sync.Mutex
	tunnels  map[string]*tunnel
}

func (g *gateway) acquire(name string) (*tunnel, func(), error) {
	if !relayName.MatchString(name) {
		return nil, nil, errors.New("invalid relay")
	}
	items, err := g.catalog.list()
	if err != nil {
		return nil, nil, err
	}
	var selected relay
	for _, node := range items {
		if node.Name == name {
			selected = node
			break
		}
	}
	if selected.Name == "" {
		return nil, nil, errors.New("relay unavailable")
	}
	g.mu.Lock()
	defer g.mu.Unlock()
	// Each relay gets its own WireGuard device. Active downloads keep their connection.
	key := selected.Name + "/" + selected.key + "/" + selected.endpoint.String()
	current := g.tunnels[key]
	if current == nil {
		if len(g.tunnels) >= 16 {
			oldest := ""
			for k, entry := range g.tunnels {
				if entry.uses == 0 && (oldest == "" || entry.lastUse.Before(g.tunnels[oldest].lastUse)) {
					oldest = k
				}
			}
			if oldest == "" {
				return nil, nil, errors.New("all relay slots are busy")
			}
			g.tunnels[oldest].device.Close()
			delete(g.tunnels, oldest)
		}
		current, err = newTunnel(g.identity, selected)
		if err != nil {
			return nil, nil, err
		}
		g.tunnels[key] = current
	}
	current.uses++
	return current, func() {
		g.mu.Lock()
		defer g.mu.Unlock()
		current.uses--
		current.lastUse = time.Now()
	}, nil
}

func client(dialer *tunnel) *http.Client {
	transport := &http.Transport{DisableKeepAlives: true, ResponseHeaderTimeout: 10 * time.Second, TLSHandshakeTimeout: 8 * time.Second}
	if dialer != nil {
		transport.DialContext = dialer.dial
	}
	return &http.Client{Transport: transport, Timeout: 10 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
}

func (g *gateway) check(w http.ResponseWriter, r *http.Request) {
	t, release, err := g.acquire(r.URL.Query().Get("relay"))
	if err != nil {
		unavailable(w)
		return
	}
	defer release()
	req, err := http.NewRequestWithContext(r.Context(), http.MethodGet, "https://am.i.mullvad.net/json", nil)
	if err != nil {
		unavailable(w)
		return
	}
	response, err := client(t).Do(req)
	if err != nil {
		unavailable(w)
		return
	}
	defer response.Body.Close()
	var result struct {
		Exit    bool   `json:"mullvad_exit_ip"`
		Relay   string `json:"mullvad_exit_ip_hostname"`
		Country string `json:"country"`
		City    string `json:"city"`
	}
	if response.StatusCode != http.StatusOK || json.NewDecoder(io.LimitReader(response.Body, 8192)).Decode(&result) != nil || !result.Exit || result.Relay != r.URL.Query().Get("relay") {
		unavailable(w)
		return
	}
	writeJSON(w, result)
}

func writeJSON(w http.ResponseWriter, result any) {
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(result)
}

func unavailable(w http.ResponseWriter) {
	http.Error(w, "Mullvad route unavailable", http.StatusBadGateway)
}

func proxyRelay(r *http.Request) string {
	value, ok := strings.CutPrefix(r.Header.Get("Proxy-Authorization"), "Basic ")
	if !ok {
		return ""
	}
	raw, err := base64.StdEncoding.DecodeString(value)
	if err != nil {
		return ""
	}
	name, password, ok := strings.Cut(string(raw), ":")
	if !ok || password != "route" || !relayName.MatchString(name) {
		return ""
	}
	return name
}

func (g *gateway) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodGet && !r.URL.IsAbs() {
		switch r.URL.Path {
		case "/relays":
			items, err := g.catalog.list()
			if err != nil {
				unavailable(w)
				return
			}
			writeJSON(w, items)
			return
		case "/check":
			g.check(w, r)
			return
		}
	}
	name := proxyRelay(r)
	if name == "" {
		http.Error(w, "No Mullvad relay selected", http.StatusForbidden)
		return
	}
	t, release, err := g.acquire(name)
	if err != nil {
		unavailable(w)
		return
	}
	defer release()
	if r.Method == http.MethodConnect {
		connect(w, r, t)
		return
	}
	if r.URL.Scheme != "http" || r.URL.Host == "" || r.URL.User != nil {
		http.Error(w, "Invalid proxy request", http.StatusBadRequest)
		return
	}
	forward := &httputil.ReverseProxy{
		Rewrite: func(p *httputil.ProxyRequest) {
			p.Out.Host = p.Out.URL.Host
			p.Out.Header.Del("Proxy-Authorization")
		},
		Transport:    client(t).Transport,
		ErrorHandler: func(w http.ResponseWriter, _ *http.Request, _ error) { unavailable(w) },
		ErrorLog:     log.New(io.Discard, "", 0),
	}
	forward.ServeHTTP(w, r)
}

func connect(w http.ResponseWriter, r *http.Request, t *tunnel) {
	upstream, err := t.dial(r.Context(), "tcp", r.Host)
	if err != nil {
		unavailable(w)
		return
	}
	defer upstream.Close()
	client, buffered, err := http.NewResponseController(w).Hijack()
	if err != nil {
		return
	}
	defer client.Close()
	deadline := time.Now().Add(2 * time.Hour)
	_ = upstream.SetDeadline(deadline)
	_ = client.SetDeadline(deadline)
	if _, err := buffered.WriteString("HTTP/1.1 200 Connection Established\r\n\r\n"); err != nil {
		return
	}
	if buffered.Flush() != nil {
		return
	}
	done := make(chan struct{})
	go func() {
		defer close(done)
		_, _ = io.Copy(upstream, buffered.Reader)
		if half, ok := upstream.(interface{ CloseWrite() error }); ok {
			_ = half.CloseWrite()
		}
	}()
	_, _ = io.Copy(client, upstream)
	_ = client.Close()
	_ = upstream.Close()
	<-done
}

func main() {
	path := os.Getenv("CIRO_MULLVAD_DEVICE")
	if path == "" {
		path = "/run/ciro-mullvad/device.conf"
	}
	file, err := os.Open(path)
	if err != nil {
		log.Fatal("Mullvad device file unavailable")
	}
	id, err := loadIdentity(file)
	_ = file.Close()
	if err != nil {
		log.Fatal("Mullvad device file rejected")
	}
	g := &gateway{catalog: catalog{client: client(nil)}, identity: id, tunnels: make(map[string]*tunnel)}
	addr := os.Getenv("CIRO_MULLVAD_LISTEN")
	if addr == "" {
		addr = ":8181"
	}
	server := &http.Server{Addr: addr, Handler: g, ReadHeaderTimeout: 5 * time.Second, IdleTimeout: 30 * time.Second, MaxHeaderBytes: 32768, ErrorLog: log.New(io.Discard, "", 0)}
	if server.ListenAndServe() != nil {
		log.Fatal("Mullvad gateway stopped")
	}
}
