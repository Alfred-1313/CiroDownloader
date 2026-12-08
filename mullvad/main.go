package main

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"log"
	"net"
	"net/http"
	"net/http/httputil"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"time"
)

type gateway struct {
	catalog  catalog
	mu       sync.Mutex
	data     string
	profiles map[string]profile
	tunnels  map[string]*tunnel
	sweep    *sweep
}

func (g *gateway) acquire(route string) (*tunnel, func(), error) {
	id, name, ok := strings.Cut(route, ".")
	if !ok || !profileID.MatchString(id) || !relayName.MatchString(name) {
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
	p, exists := g.profiles[id]
	if !exists || !slices.Contains(p.Relays, name) {
		return nil, nil, errors.New("relay does not belong to profile")
	}
	// Each relay gets its own WireGuard device. Active downloads keep their connection.
	key := route + "/" + selected.key + "/" + selected.endpoint.String()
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
		current, err = newTunnel(identity{privateKey: p.Key, addresses: p.Addresses}, selected)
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

type probeResult struct {
	Exit  bool   `json:"mullvad_exit_ip"`
	Relay string `json:"mullvad_exit_ip_hostname"`
	MS    int64  `json:"ms"`
}

func (g *gateway) probe(ctx context.Context, route string) (probeResult, error) {
	start := time.Now()
	_, name, _ := strings.Cut(route, ".")
	t, release, err := g.acquire(route)
	if err != nil {
		return probeResult{}, err
	}
	defer release()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "https://am.i.mullvad.net/json", nil)
	if err != nil {
		return probeResult{}, err
	}
	response, err := client(t).Do(req)
	if err != nil {
		return probeResult{}, err
	}
	defer response.Body.Close()
	var result probeResult
	if response.StatusCode != http.StatusOK || json.NewDecoder(io.LimitReader(response.Body, 8192)).Decode(&result) != nil || !result.Exit || result.Relay != name {
		return probeResult{}, errors.New("Mullvad exit could not be verified")
	}
	result.MS = time.Since(start).Milliseconds()
	return result, nil
}

func (g *gateway) check(w http.ResponseWriter, r *http.Request) {
	result, err := g.probe(r.Context(), r.URL.Query().Get("route"))
	if err != nil {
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
	id, relay, route := strings.Cut(name, ".")
	if !ok || password != "route" || !route || !profileID.MatchString(id) || !relayName.MatchString(relay) {
		return ""
	}
	return name
}

func (g *gateway) ServeHTTP(w http.ResponseWriter, r *http.Request) {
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
	data := os.Getenv("CIRO_MULLVAD_DATA")
	if data == "" {
		data = "/var/lib/ciro-mullvad"
	}
	g := &gateway{catalog: catalog{client: client(nil)}, data: data, profiles: make(map[string]profile), tunnels: make(map[string]*tunnel)}
	if g.loadProfiles() != nil {
		log.Fatal("Mullvad profiles unavailable")
	}
	socket := os.Getenv("CIRO_MULLVAD_SOCKET")
	if socket == "" {
		socket = "/run/ciro-mullvad-control/api.sock"
	}
	if info, err := os.Lstat(socket); err == nil {
		if info.Mode()&os.ModeSocket == 0 || os.Remove(socket) != nil {
			log.Fatal("Mullvad control path unavailable")
		}
	}
	listener, err := net.Listen("unix", socket)
	if err != nil || os.Chmod(socket, 0600) != nil {
		log.Fatal("Mullvad control unavailable")
	}
	_ = os.Chmod(filepath.Dir(socket), 0700)
	control := &http.Server{Handler: http.HandlerFunc(g.manage), ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 15 * time.Second, WriteTimeout: 20 * time.Second, MaxHeaderBytes: 8192, ErrorLog: log.New(io.Discard, "", 0)}
	go func() {
		if control.Serve(listener) != nil {
			log.Fatal("Mullvad control stopped")
		}
	}()
	addr := os.Getenv("CIRO_MULLVAD_LISTEN")
	if addr == "" {
		addr = ":8181"
	}
	server := &http.Server{Addr: addr, Handler: g, ReadHeaderTimeout: 5 * time.Second, IdleTimeout: 30 * time.Second, MaxHeaderBytes: 32768, ErrorLog: log.New(io.Discard, "", 0)}
	if server.ListenAndServe() != nil {
		log.Fatal("Mullvad gateway stopped")
	}
}
