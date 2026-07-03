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

# Normalize line endings — Git for Windows silently converts LF → CRLF on
# checkout when `core.autocrlf=true` (its default). When those CRLF files
# get copied into this Linux container, bash chokes on `\r` in shebang
# lines ("env: 'bash\r': No such file or directory") and the container
# exits with code 127.
#
# We strip trailing `\r` from every interpreted/config file inside the
# image so the build is bulletproof — regardless of whether the user
# cloned on Linux, Mac, WSL, native Windows Git, or downloaded a ZIP.
# Binary files (PNG/JPG/PDF/tar/zip/woff/wav/mp3/mp4/db/sqlite) are left
# alone. Requires `sed` which coreutils brings in.
RUN find /app -type f \( \
        -name "*.sh"       -o -name "*.py"       -o -name "*.php" \
        -o -name "*.yml"   -o -name "*.yaml"     -o -name "*.json" \
        -o -name "*.service" -o -name "*.timer"  -o -name "*.conf" \
        -o -name "*.md"    -o -name "*.ini"      -o -name "*.cfg" \
        -o -name "*.toml"  -o -name "*.env"      -o -name "*.env.*" \
        -o -name "*.sql"   -o -name "*.js"       -o -name "*.mjs" \
        -o -name "*.ts"    -o -name "*.css"      -o -name "*.html" \
        -o -name "Dockerfile" -o -name "VERSION" -o -name "LICENSE" \
        -o -name ".gitattributes" \
    \) -exec sed -i 's/\r$//' {} \; 2>/dev/null || true

# Also strip \r from unextension files that need to be Unix-shell-runnable
# (the bundled `kali` CLI, entrypoints, etc.)
RUN [ -f /app/workspace/_kali_independence/bin/kali ] && \
      sed -i 's/\r$//' /app/workspace/_kali_independence/bin/kali || true
RUN [ -f /app/docker/entrypoint.sh ] && \
      sed -i 's/\r$//' /app/docker/entrypoint.sh || true
RUN [ -f /app/start.sh ] && sed -i 's/\r$//' /app/start.sh || true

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
