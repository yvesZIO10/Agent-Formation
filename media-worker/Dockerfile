# Le préparateur de vidéos : construit en Rust, tourne avec ffmpeg, ne parle qu'à la plateforme.
FROM rust:1.90-slim-bookworm@sha256:64232e656c058f4468e8d024e990acff04f0fd5a5c0a88a574dc37773d7325c9 AS build
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg && rm -rf /var/lib/apt/lists/*
WORKDIR /src
COPY Cargo.toml Cargo.lock* ./
COPY src ./src
# Les tests passent sur un vrai ffmpeg avant que l'image existe.
RUN cargo test --release --locked
RUN cargo build --release --locked

FROM debian:bookworm-20251020-slim@sha256:78d2f66e0fec9e5a39fb2c72ea5e052b548df75602b5215ed01a17171529f706
# Chromium rend le guide mis en scène (PDF, PNG) : il n'ouvre que les pages signées de la plateforme (retours du 10/11).
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg ca-certificates chromium fonts-inter && rm -rf /var/lib/apt/lists/* \
    && useradd --system --home /work --create-home media
COPY --from=build /src/target/release/media-worker /usr/local/bin/media-worker
USER media
WORKDIR /work
ENTRYPOINT ["/usr/local/bin/media-worker"]
