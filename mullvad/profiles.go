package main

import (
	"archive/zip"
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/netip"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"unicode"
)

const maxArchive = 2 << 20
const maxProfiles = 5

var profileID = regexp.MustCompile(`^[a-f0-9]{16}$`)

type profile struct {
	ID        string       `json:"id"`
	Name      string       `json:"name"`
	Key       string       `json:"key"`
	Addresses []netip.Addr `json:"addresses"`
	Relays    []string     `json:"relays"`
}

type profileView struct {
	ID     string `json:"id"`
	Name   string `json:"name"`
	Relays int    `json:"relays"`
}

func deviceID(key string) string {
	sum := sha256.Sum256([]byte(key))
	return hex.EncodeToString(sum[:8])
}

func label(value string) string {
	value = strings.TrimSuffix(strings.TrimSpace(value), ".zip")
	clean := strings.Map(func(r rune) rune {
		if unicode.IsLetter(r) || unicode.IsNumber(r) || strings.ContainsRune(" -_.", r) {
			return r
		}
		return -1
	}, value)
	runes := []rune(clean)
	if len(runes) > 40 {
		runes = runes[:40]
	}
	if len(runes) == 0 {
		return "Mullvad"
	}
	return string(runes)
}

func parseArchive(data []byte, name string, nodes []relay) (profile, error) {
	archive, err := zip.NewReader(bytes.NewReader(data), int64(len(data)))
	if err != nil || len(archive.File) == 0 || len(archive.File) > 2000 {
		return profile{}, errors.New("invalid ZIP")
	}
	keys := make(map[string]string, len(nodes))
	for _, node := range nodes {
		keys[node.Name] = node.key
	}
	var result profile
	seen := make(map[string]bool)
	var total uint64
	for _, file := range archive.File {
		if strings.ContainsAny(file.Name, "\\:\x00") || strings.HasPrefix(file.Name, "/") ||
			strings.Contains("/"+file.Name+"/", "/../") || file.Mode()&os.ModeSymlink != 0 {
			return profile{}, errors.New("invalid ZIP entry")
		}
		if file.FileInfo().IsDir() || !strings.HasSuffix(file.Name, ".conf") {
			continue
		}
		if file.UncompressedSize64 > 8192 {
			return profile{}, errors.New("oversized profile entry")
		}
		total += file.UncompressedSize64
		if total > 4<<20 {
			return profile{}, errors.New("oversized archive contents")
		}
		relay := strings.TrimSuffix(path.Base(file.Name), ".conf")
		if keys[relay] == "" {
			continue
		}
		r, err := file.Open()
		if err != nil {
			return profile{}, errors.New("invalid profile entry")
		}
		config, err := io.ReadAll(io.LimitReader(r, 8193))
		_ = r.Close()
		if err != nil || len(config) > 8192 {
			return profile{}, errors.New("invalid profile contents")
		}
		id, err := loadIdentity(bytes.NewReader(config))
		if err != nil {
			return profile{}, err
		}
		if profilePeerKey(config) != keys[relay] {
			continue
		}
		if result.ID == "" {
			result = profile{ID: deviceID(id.privateKey), Name: label(name), Key: id.privateKey, Addresses: id.addresses}
		}
		if result.Key != id.privateKey || !slices.Equal(result.Addresses, id.addresses) {
			return profile{}, errors.New("multiple devices in one ZIP")
		}
		if !seen[relay] {
			result.Relays = append(result.Relays, relay)
			seen[relay] = true
		}
	}
	if len(result.Relays) == 0 {
		return profile{}, errors.New("no catalog-matched Mullvad files")
	}
	slices.Sort(result.Relays)
	return result, nil
}

func profilePeerKey(config []byte) string {
	inPeer := false
	for _, line := range strings.Split(string(config), "\n") {
		line = strings.TrimSpace(line)
		if strings.HasPrefix(line, "[") {
			inPeer = line == "[Peer]"
			continue
		}
		key, value, ok := strings.Cut(line, "=")
		if inPeer && ok && strings.TrimSpace(key) == "PublicKey" {
			return keyHex(strings.TrimSpace(value))
		}
	}
	return ""
}

func (g *gateway) save(p profile) error {
	g.mu.Lock()
	defer g.mu.Unlock()
	if old, exists := g.profiles[p.ID]; exists {
		if !slices.Equal(p.Addresses, old.Addresses) {
			return errors.New("device address changed")
		}
		merged := append(slices.Clone(old.Relays), p.Relays...)
		slices.Sort(merged)
		p.Relays = slices.Compact(merged)
		p.Name = old.Name
	} else if len(g.profiles) >= maxProfiles {
		return errors.New("profile limit")
	}
	file, err := os.CreateTemp(g.data, ".profile-*")
	if err != nil {
		return err
	}
	defer os.Remove(file.Name())
	err = json.NewEncoder(file).Encode(p)
	if err == nil {
		err = file.Sync()
	}
	if closeErr := file.Close(); err == nil {
		err = closeErr
	}
	if err != nil {
		return err
	}
	if err = os.Rename(file.Name(), filepath.Join(g.data, p.ID+".json")); err != nil {
		return err
	}
	g.profiles[p.ID] = p
	return nil
}

func (g *gateway) loadProfiles() error {
	entries, err := os.ReadDir(g.data)
	if err != nil {
		return err
	}
	for _, entry := range entries {
		name := strings.TrimSuffix(entry.Name(), ".json")
		if !profileID.MatchString(name) || entry.Name() != name+".json" || !entry.Type().IsRegular() {
			continue
		}
		file, err := os.Open(filepath.Join(g.data, entry.Name()))
		if err != nil {
			return err
		}
		var p profile
		err = json.NewDecoder(io.LimitReader(file, 128<<10)).Decode(&p)
		_ = file.Close()
		if err != nil || p.ID != name || p.ID != deviceID(p.Key) || len(p.Addresses) < 1 || len(p.Addresses) > 2 {
			return errors.New("invalid saved VPN profile")
		}
		g.profiles[p.ID] = p
	}
	return nil
}

func (g *gateway) views() []profileView {
	g.mu.Lock()
	defer g.mu.Unlock()
	result := make([]profileView, 0, len(g.profiles))
	for _, p := range g.profiles {
		result = append(result, profileView{p.ID, p.Name, len(p.Relays)})
	}
	slices.SortFunc(result, func(a, b profileView) int { return strings.Compare(a.Name+a.ID, b.Name+b.ID) })
	return result
}

func (g *gateway) remove(id string) error {
	if !profileID.MatchString(id) {
		return errors.New("invalid profile")
	}
	g.mu.Lock()
	defer g.mu.Unlock()
	if err := os.Remove(filepath.Join(g.data, id+".json")); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	delete(g.profiles, id)
	for key, tunnel := range g.tunnels {
		if strings.HasPrefix(key, id+".") {
			tunnel.device.Close()
			delete(g.tunnels, key)
		}
	}
	if g.sweep != nil && g.sweep.Profile == id {
		g.sweep.cancel()
		g.sweep = nil
	}
	return nil
}

func (g *gateway) locations(id, country string) ([]relay, error) {
	nodes, err := g.catalog.list()
	if err != nil {
		return nil, err
	}
	g.mu.Lock()
	p, exists := g.profiles[id]
	g.mu.Unlock()
	if !exists {
		return nil, errors.New("profile missing")
	}
	result := make([]relay, 0, len(p.Relays))
	for _, node := range nodes {
		if (country == "" || node.Code == country) && slices.Contains(p.Relays, node.Name) {
			result = append(result, node)
		}
	}
	return result, nil
}

func (g *gateway) manage(w http.ResponseWriter, r *http.Request) {
	q := r.URL.Query()
	switch r.Method + " " + r.URL.Path {
	case "GET /profiles":
		writeJSON(w, g.views())
	case "GET /relays":
		nodes, err := g.locations(q.Get("profile"), q.Get("country"))
		if err != nil {
			unavailable(w)
			return
		}
		writeJSON(w, nodes)
	case "POST /import":
		data, err := io.ReadAll(http.MaxBytesReader(w, r.Body, maxArchive))
		if err != nil {
			http.Error(w, "Invalid ZIP", 400)
			return
		}
		nodes, err := g.catalog.list()
		if err != nil {
			unavailable(w)
			return
		}
		p, err := parseArchive(data, q.Get("name"), nodes)
		if err != nil {
			http.Error(w, "Invalid ZIP", 400)
			return
		}
		if g.save(p) != nil {
			http.Error(w, "Could not save profile", 409)
			return
		}
		writeJSON(w, profileView{p.ID, p.Name, len(p.Relays)})
	case "POST /remove":
		if g.remove(q.Get("profile")) != nil {
			http.Error(w, "Could not remove profile", 400)
			return
		}
		writeJSON(w, map[string]bool{"removed": true})
	case "GET /check":
		g.check(w, r)
	case "POST /ping":
		g.startSweep(w, q.Get("profile"), q.Get("country"))
	case "GET /ping":
		g.sweepResult(w, q.Get("profile"), q.Get("country"))
	default:
		http.NotFound(w, r)
	}
}
