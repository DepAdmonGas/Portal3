#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
FILES=(
  app/Controllers/ConfiguracionController.php
  app/Services/ChecadorAccessService.php
  app/Services/ChecadorAclSerializationService.php
  app/Services/ChecadorV2PermissionService.php
  app/Services/ChecadorStationIncidenceResponsibilitySqlService.php
  app/Services/ChecadorStationIncidenceResponsibilityResolver.php
  app/Services/ChecadorStationIncidenceResponsibilityPublicationService.php
  tests/checador_auth02b_mariadb_regression.php
  tests/checador_auth02c_resolver_mariadb_regression.php
  tests/checador_auth02d_publication_mariadb_regression.php
  tests/fixtures/checador_auth02d_acl_controller_router.php
)

for version in 8.2 8.3.37 8.4; do
  suffix="${version//./}"
  [[ "$version" == "8.3.37" ]] && suffix="83"
  variable="AUTH02D_PHP_${suffix}_IMAGE"
  default_tag="$version"
  [[ "$version" == "8.3.37" ]] && default_tag="8.3.37"
  image="${!variable:-docker.io/library/php:${default_tag}-cli-alpine}"
  echo "PHP_RUNTIME_LINT=$version"
  podman run --rm --volume "$ROOT:/src:ro" --entrypoint sh "$image" -c '
    set -eu
    php -v | head -n 1
    shift
    for file in "$@"; do php -l "/src/$file"; done
  ' lint-runner "${FILES[@]}"
done
