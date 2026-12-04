FROM debian:bookworm-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends libreoffice-calc python3 \
    && rm -rf /var/lib/apt/lists/*
COPY --chmod=755 docker/spreadsheet-check /usr/local/bin/spreadsheet-check
ENTRYPOINT ["spreadsheet-check"]
