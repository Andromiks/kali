# ──────────────────────────────────────────────────────────────────────────
# Kali — Docker image (Kali Linux based)
#
# Self-hosted autonomous AI companion built on Kali Linux. Ships lean by
# default (~500 MB). The full Kali APT repo is one command away from any
# of the 600+ Kali security tools (nmap, maigret, hashcat, john, sqlmap,
# wireshark-cli, etc).
#
# Build:  docker build -t kali .
# Run:    docker compose up -d   (recommended)
# Open:   http://localhost:8081
#
# To add Kali tools after first run:
#   docker exec -it kali bash
#   apt update && apt install -y nmap maigret hashcat   # (or whatever you need)
#
# @author Andromiks (https://github.com/Andromiks)
# @project Kali — https://github.com/Andromiks/kali
# ──────────────────────────────────────────────────────────────────────────
FROM kalilinux/kali-rolling

LABEL org.opencontainers.image.title="Kali"
LABEL org.opencontainers.image.description="Self-hosted autonomous AI companion (Kali Linux based)"
LABEL org.opencontainers.image.authors="Andromiks (https://github.com/Andromiks)"
LABEL org.opencontainers.image.source="https://github.com/Andromiks/kali"

ENV DEBIAN_FRONTEND=noninteractive
ENV LANG=C.UTF-8
ENV LC_ALL=C.UTF-8
ENV KALI_IN_DOCKER=1

# ── Core runtime ──────────────────────────────────────────────────────────
# PHP for the dashboard. Python for the learning loop. coreutils + bash for
# the [CMD] block executor. curl for outbound HTTPS. ca-certificates so SSL
# to Ollama Cloud / Anthropic / OpenAI works out of the box.
RUN apt-get update && apt-get install -y --no-install-recommends \
        php-cli \
        php-sqlite3 \
        php-curl \
        php-mbstring \
        php-xml \
        php-zip \
        python3 \
        python3-pip \
        python3-requests \
        python3-bcrypt \
        sqlite3 \
        curl \
        ca-certificates \
        bash \
        coreutils \
        procps \
        net-tools \
        iputils-ping \
        dnsutils \
        jq \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# ── App ───────────────────────────────────────────────────────────────────
WORKDIR /app
COPY . /app

# Make the bundled `kali` CLI executable (tar/clone can strip the bit).
RUN if [ -f /app/workspace/_kali_independence/bin/kali ]; then \
        chmod +x /app/workspace/_kali_independence/bin/kali || true; \
    fi

# Make the dashboard tree writable at runtime (settings.json, auth.db,
# sessions, logs all get created/updated here).
RUN chmod -R u+rwX /app/workspace/dashboard || true

# Entrypoint wires runtime data into a persistent /data volume.
RUN chmod +x /app/docker/entrypoint.sh

EXPOSE 8081

ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["php", "-S", "0.0.0.0:8081", "-t", "/app/workspace/dashboard"]
