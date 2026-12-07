package main

import (
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/netip"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"
)

const relayURL = "https://api.mullvad.net/public/relays/wireguard/v1/"

var relayName = regexp.MustCompile(`^[a-z]{2}-[a-z0-9]{2,8}-wg-[0-9]{1,4}$`)

type relay struct {
	Name     string `json:"name"`
	Country  string `json:"country"`
	Code     string `json:"code"`
	City     string `json:"city"`
	endpoint netip.AddrPort
	key      string
}

type catalog struct {
	mu     sync.Mutex
	items  []relay
	until  time.Time
	client *http.Client
}

func (c *catalog) list() ([]relay, error) {
	c.mu.Lock()
	defer c.mu.Unlock()
	if time.Now().Before(c.until) {
		if len(c.items) == 0 {
			return nil, errors.New("relay catalog unavailable")
		}
		return c.items, nil
	}
	items, err := c.fetch()
	if err != nil {
		c.until = time.Now().Add(20 * time.Second)
		if len(c.items) != 0 {
			return c.items, nil
		}
		return nil, err
	}
	c.items = items
	c.until = time.Now().Add(15 * time.Minute)
	return c.items, nil
}

func (c *catalog) fetch() ([]relay, error) {
	response, err := c.client.Get(relayURL)
	if err != nil {
		return nil, err
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return nil, errors.New("relay catalog refused")
	}
	return decodeRelays(io.LimitReader(response.Body, 4<<20))
}

func decodeRelays(input io.Reader) ([]relay, error) {
	var data struct {
		Countries []struct {
			Name, Code string
			Cities     []struct {
				Name   string
				Relays []struct {
					Hostname string
					IPv4     string `json:"ipv4_addr_in"`
					Key      string `json:"public_key"`
				}
			}
		}
	}
	if err := json.NewDecoder(input).Decode(&data); err != nil {
		return nil, err
	}
	var items []relay
	seen := make(map[string]bool)
	for _, country := range data.Countries {
		for _, city := range country.Cities {
			for _, node := range city.Relays {
				ip, err := netip.ParseAddr(node.IPv4)
				key := keyHex(node.Key)
				if err != nil || !ip.Is4() || !publicIP(ip) || key == "" || !relayName.MatchString(node.Hostname) ||
					!strings.HasPrefix(node.Hostname, country.Code+"-") || len(country.Code) != 2 || seen[node.Hostname] {
					continue
				}
				seen[node.Hostname] = true
				items = append(items, relay{node.Hostname, country.Name, country.Code, city.Name, netip.AddrPortFrom(ip, 51820), key})
			}
		}
	}
	if len(items) == 0 || len(items) > 4000 {
		return nil, errors.New("invalid relay catalog")
	}
	sort.Slice(items, func(i, j int) bool { return items[i].Name < items[j].Name })
	return items, nil
}

func keyHex(value string) string {
	b, err := base64.StdEncoding.DecodeString(value)
	if err != nil || len(b) != 32 || value == "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=" {
		return ""
	}
	return hex.EncodeToString(b)
}
