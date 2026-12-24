#!/bin/sh
# Prints an .env with fresh throwaway passwords, for containers that live only as long as the checks
set -eu
sed -e "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" \
    -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -hex 16)|" \
    -e "s|^REDIS_PASSWORD=.*|REDIS_PASSWORD=$(openssl rand -hex 16)|" \
    "$(dirname "$0")/../../.env.example"
