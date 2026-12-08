package main

import (
	"context"
	"net/http"
	"sync"
	"time"
)

type sweep struct {
	Profile string           `json:"profile"`
	Country string           `json:"country"`
	Total   int              `json:"total"`
	Results map[string]int64 `json:"results"`
	cancel  context.CancelFunc
}

func (g *gateway) startSweep(w http.ResponseWriter, id, country string) {
	nodes, err := g.locations(id, country)
	if err != nil || len(nodes) == 0 {
		unavailable(w)
		return
	}
	g.mu.Lock()
	if g.sweep != nil && len(g.sweep.Results) < g.sweep.Total {
		g.mu.Unlock()
		g.sweepResult(w, id, country)
		return
	}
	if _, exists := g.profiles[id]; !exists {
		g.mu.Unlock()
		unavailable(w)
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Minute)
	task := &sweep{Profile: id, Country: country, Total: len(nodes), Results: map[string]int64{}, cancel: cancel}
	g.sweep = task
	g.mu.Unlock()
	go g.runSweep(ctx, task, nodes)
	g.sweepResult(w, id, country)
}

func (g *gateway) runSweep(ctx context.Context, task *sweep, nodes []relay) {
	defer task.cancel()
	jobs := make(chan relay)
	var workers sync.WaitGroup
	for i := 0; i < 6; i++ {
		workers.Add(1)
		go func() {
			defer workers.Done()
			for node := range jobs {
				result, err := g.probe(ctx, task.Profile+"."+node.Name)
				ms := result.MS
				if err != nil {
					ms = -1
				}
				g.mu.Lock()
				task.Results[node.Name] = ms
				g.mu.Unlock()
			}
		}()
	}
	for _, node := range nodes {
		jobs <- node
	}
	close(jobs)
	workers.Wait()
}

func (g *gateway) sweepResult(w http.ResponseWriter, id, country string) {
	g.mu.Lock()
	defer g.mu.Unlock()
	if g.sweep == nil || g.sweep.Profile != id || g.sweep.Country != country {
		writeJSON(w, map[string]bool{"busy": g.sweep != nil && len(g.sweep.Results) < g.sweep.Total})
		return
	}
	writeJSON(w, g.sweep)
}
