#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
dockerfile="$repo_root/Dockerfile"
entrypoint="$repo_root/deploy/container/entrypoint.sh"

if grep -Fq "<digest>" "$dockerfile"; then
  echo "Dockerfile still contains unresolved <digest> placeholder." >&2
  exit 1
fi

expected_private='FROM 850335719356.dkr.ecr.us-east-2.amazonaws.com/hectv-wp-production@sha256:af0303737854e2005f9daa3616f97f9270e1513e3fd71e91ee1f5cb9b9fa99e7 AS ads-private'
if [ "$(grep -Fxc "$expected_private" "$dockerfile")" -ne 1 ]; then
  echo "Dockerfile must pin the exact verified ads-private ECR digest exactly once." >&2
  exit 1
fi

expected_base_wp='FROM wordpress:php8.2-apache@sha256:680df6fd52a1ec7948deb6ca5fa57f1bca0d5d062396ffd0c57b8b4f24adc23f'
if [ "$(grep -Fxc "$expected_base_wp" "$dockerfile")" -ne 1 ]; then
  echo "Dockerfile must retain the pinned wordpress:php8.2-apache base digest." >&2
  exit 1
fi

expected_base_zip='ADD --checksum=sha256:972695d26492c1d46dbb7bd16821880099dc92899bd4c18bcffc7f647921ff1e \'
if [ "$(grep -Fxc "$expected_base_zip" "$dockerfile")" -ne 1 ] || \
   [ "$(grep -Fc 'https://downloads.wordpress.org/plugin/advanced-ads.2.0.31.zip /tmp/advanced-ads.zip' "$dockerfile")" -ne 1 ]; then
  echo "Dockerfile must pin advanced-ads 2.0.31 with verified sha256 exactly once." >&2
  exit 1
fi

for copy_line in \
  'COPY --from=wpgraphql /opt/plugins/advanced-ads /var/www/html/wp-content/plugins/advanced-ads' \
  'COPY --from=ads-private /plugins/advanced-ads-pro /var/www/html/wp-content/plugins/advanced-ads-pro' \
  'COPY --from=ads-private /plugins/advanced-ads-tracking /var/www/html/wp-content/plugins/advanced-ads-tracking'
do
  if [ "$(grep -Fxc "$copy_line" "$dockerfile")" -ne 1 ]; then
    echo "Dockerfile missing exact plugin COPY line (expected once): $copy_line" >&2
    exit 1
  fi
done

if grep -Eiq '(wp[[:space:]]+plugin[[:space:]]+activate|activate_plugin|HECTV_AD_TRACKING_ENABLED)' "$dockerfile" "$entrypoint"; then
  echo "Dockerfile or entrypoint must not activate plugins or enable ad tracking." >&2
  exit 1
fi

php "$repo_root/tests/hectv-ad-placements.php"
php "$repo_root/tests/hectv-scheduled-posts-timezone.php"

echo "Ads plugin image contract test passed."
