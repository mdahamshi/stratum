#!/usr/bin/env bash
set -euo pipefail

if [ -z "${GHCR_TOKEN:-}" ]; then
    echo "ERROR: GHCR_TOKEN is not set. Set it to authenticate with GHCR." >&2
    exit 1
fi

SHA="${GIT_SHA:-$(git rev-parse --short HEAD)}"
REGISTRY="${GHCR_REGISTRY:-ghcr.io}"
REPO="${GHCR_REPO}"

if [ -z "${REPO:-}" ]; then
    echo "ERROR: GHCR_REPO is not set." >&2
    exit 1
fi

docker build -t "${REGISTRY}/${REPO}:latest" -t "${REGISTRY}/${REPO}:${SHA}" .

echo "${GHCR_TOKEN}" | docker login "${REGISTRY}" --username "${GHCR_USER:-}" --password-stdin

docker push "${REGISTRY}/${REPO}:latest"
docker push "${REGISTRY}/${REPO}:${SHA}"
