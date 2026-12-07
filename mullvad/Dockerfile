FROM golang:1.25-alpine AS build
WORKDIR /src
COPY mullvad/go.mod mullvad/go.sum ./
RUN go mod download
COPY mullvad/*.go ./
RUN go test ./... && CGO_ENABLED=0 go build -trimpath -o /ciro-mullvad .

FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates \
    && rm -rf /var/lib/apt/lists/*
COPY --from=build /ciro-mullvad /usr/local/bin/ciro-mullvad
USER 10002:10002
ENTRYPOINT ["/usr/local/bin/ciro-mullvad"]
