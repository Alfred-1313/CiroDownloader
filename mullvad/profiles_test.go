package main

import (
	"archive/zip"
	"bytes"
	"encoding/base64"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"testing"
)

func fixtureZIP(t *testing.T, name string, device, peer byte) []byte {
	t.Helper()
	var data bytes.Buffer
	file := zip.NewWriter(&data)
	entry, err := file.Create(name)
	if err != nil {
		t.Fatal(err)
	}
	key := func(value byte) string { return base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{value}, 32)) }
	if _, err := fmt.Fprintf(entry, "[Interface]\nPrivateKey=%s\nAddress=10.64.10.1/32\n[Peer]\nPublicKey=%s\nEndpoint=192.0.2.1:51820\n", key(device), key(peer)); err != nil {
		t.Fatal(err)
	}
	if err := file.Close(); err != nil {
		t.Fatal(err)
	}
	return data.Bytes()
}

func TestImportsSeparateDevicesAndRemovesOnlyOne(t *testing.T) {
	const name = "us-nyc-wg-001"
	key := base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{3}, 32))
	nodes := []relay{{Name: name, key: keyHex(key)}}
	registry := &gateway{data: t.TempDir(), profiles: map[string]profile{}}
	first, err := parseArchive(fixtureZIP(t, name+".conf", 1, 3), "First.zip", nodes)
	if err != nil {
		t.Fatal(err)
	}
	second, err := parseArchive(fixtureZIP(t, name+".conf", 2, 3), "Second.zip", nodes)
	if err != nil || first.ID == second.ID {
		t.Fatal("the profiles did not get independent device identifiers")
	}
	for _, p := range []profile{first, second, first} {
		if err := registry.save(p); err != nil {
			t.Fatal(err)
		}
		info, err := os.Stat(filepath.Join(registry.data, p.ID+".json"))
		if err != nil {
			t.Fatal(err)
		}
		if runtime.GOOS != "windows" && info.Mode().Perm()&0077 != 0 {
			t.Fatal("profile is readable outside the gateway owner")
		}
	}
	reopened := &gateway{data: registry.data, profiles: map[string]profile{}}
	if err := reopened.loadProfiles(); err != nil || len(reopened.views()) != 2 {
		t.Fatal("the two devices did not survive reloading the registry")
	}
	if reopened.remove(first.ID) != nil || len(reopened.views()) != 1 || reopened.views()[0].ID != second.ID {
		t.Fatal("deleting one profile changed the other")
	}
	if _, err := parseArchive(fixtureZIP(t, "../"+name+".conf", 1, 3), "Invalid.zip", nodes); err == nil {
		t.Fatal("archive paths must stay relative")
	}
	if _, err := parseArchive(fixtureZIP(t, name+".conf", 1, 4), "Invalid.zip", nodes); err == nil {
		t.Fatal("an entry with a mismatched relay public key was imported")
	}
}
