#!/usr/bin/env bash
# CI helper for dev-env.yml: the cm-dev image (built from docker/dev/ when this
# pull request changes it, otherwise the published one) and a database image
# (the argument, or .dev.env's DB_IMAGE). Pulling or building doesn't count
# toward bin/dev's times.
#
#   .github/scripts/dev-image.sh [DB_IMAGE]
set -euo pipefail

git fetch --quiet --depth=1 origin main
if git diff --quiet FETCH_HEAD HEAD -- docker/dev; then
	start=$(date +%s)
	docker pull --quiet ghcr.io/performant-web/cm-dev:most-common
	echo "Pulled the published image in $(($(date +%s) - start)) s"
else
	docker build --quiet -f docker/dev/Dockerfile -t ghcr.io/performant-web/cm-dev:most-common .
	echo "Built the image from this pull request"
fi
db="${1:-$(sed -n 's/^DB_IMAGE=//p' .dev.env)}"
docker pull --quiet "$db"
