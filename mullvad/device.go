package main

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/netip"
	"strconv"
	"strings"
	"time"

	"golang.zx2c4.com/wireguard/conn"
	"golang.zx2c4.com/wireguard/device"
	"golang.zx2c4.com/wireguard/tun/netstack"
)

type identity struct {
	privateKey string
	addresses  []netip.Addr
}

// Only the registered device identity is read. Peer endpoints and keys come from Mullvad's HTTPS catalog.
func loadIdentity(input io.Reader) (identity, error) {
	var id identity
	scanner := bufio.NewScanner(io.LimitReader(input, 8192))
	inside := false
	for scanner.Scan() {
		line := strings.TrimSpace(strings.TrimPrefix(scanner.Text(), "\uFEFF"))
		if strings.HasPrefix(line, "[") {
			inside = line == "[Interface]"
			continue
		}
		key, value, ok := strings.Cut(line, "=")
		if !inside || !ok {
			continue
		}
		switch strings.TrimSpace(key) {
		case "PrivateKey":
			id.privateKey = keyHex(strings.TrimSpace(value))
		case "Address":
			for _, address := range strings.Split(value, ",") {
				prefix, err := netip.ParsePrefix(strings.TrimSpace(address))
				if err != nil || !prefix.Addr().IsPrivate() || prefix.Bits() != prefix.Addr().BitLen() {
					continue
				}
				id.addresses = append(id.addresses, prefix.Addr())
			}
		}
	}
	if scanner.Err() != nil || id.privateKey == "" || len(id.addresses) == 0 || len(id.addresses) > 2 {
		return identity{}, errors.New("invalid Mullvad device file")
	}
	return id, nil
}

type tunnel struct {
	device  *device.Device
	network *netstack.Net
	uses    int
	lastUse time.Time
}

func newTunnel(id identity, node relay) (*tunnel, error) {
	tun, network, err := netstack.CreateNetTUN(id.addresses, []netip.Addr{netip.MustParseAddr("10.64.0.1")}, 1380)
	if err != nil {
		return nil, err
	}
	wg := device.NewDevice(tun, conn.NewDefaultBind(), device.NewLogger(device.LogLevelSilent, ""))
	params := fmt.Sprintf("private_key=%s\npublic_key=%s\nendpoint=%s\nallowed_ip=0.0.0.0/0\nallowed_ip=::/0\n", id.privateKey, node.key, node.endpoint)
	if err = wg.IpcSet(params); err == nil {
		err = wg.Up()
	}
	if err != nil {
		wg.Close()
		return nil, errors.New("WireGuard setup failed")
	}
	return &tunnel{device: wg, network: network}, nil
}

var blockedIPs = []netip.Prefix{
	netip.MustParsePrefix("0.0.0.0/8"), netip.MustParsePrefix("100.64.0.0/10"),
	netip.MustParsePrefix("192.0.0.0/24"), netip.MustParsePrefix("198.18.0.0/15"),
	netip.MustParsePrefix("64:ff9b::/96"), netip.MustParsePrefix("2002::/16"),
}

func publicIP(addr netip.Addr) bool {
	addr = addr.Unmap()
	if !addr.IsGlobalUnicast() || addr.IsPrivate() {
		return false
	}
	for _, prefix := range blockedIPs {
		if prefix.Contains(addr) {
			return false
		}
	}
	return true
}

func (t *tunnel) dial(ctx context.Context, network, address string) (net.Conn, error) {
	ctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	defer cancel()
	host, port, err := net.SplitHostPort(address)
	if err != nil || (port != "443" && port != "80") {
		return nil, errors.New("unsupported proxy destination")
	}
	ip, err := netip.ParseAddr(host)
	addresses := []string{host}
	if err != nil {
		addresses, err = t.network.LookupContextHost(ctx, host)
		if err != nil {
			return nil, err
		}
	} else if !publicIP(ip) {
		return nil, errors.New("private proxy destination")
	}
	for _, addr := range addresses {
		ip, err = netip.ParseAddr(addr)
		if err != nil || !publicIP(ip) {
			continue
		}
		portNumber, _ := strconv.Atoi(port)
		connection, err := t.network.DialContextTCPAddrPort(ctx, netip.AddrPortFrom(ip.Unmap(), uint16(portNumber)))
		if err == nil {
			return connection, nil
		}
	}
	return nil, errors.New("WireGuard destination unavailable")
}
