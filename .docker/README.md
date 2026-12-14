# Docker test images

The images need no GPU.

## `vrt.Dockerfile` — deterministic 2D pixel VRT

Pinned Alpine so FreeType/libgd output is byte-identical across machines. Runs
the `tests/Testing/` snapshot suite (shapes, scenes, fonts, UI widgets).

```sh
docker build -f .docker/vrt.Dockerfile -t phpolygon-vrt .
# verify
docker run --rm -v "$(pwd)":/app -w /app phpolygon-vrt \
  sh -c 'composer install --ignore-platform-reqs && vendor/bin/phpunit tests/Testing/'
# regenerate snapshots
docker run --rm -v "$(pwd)":/app -w /app phpolygon-vrt \
  sh -c 'composer install --ignore-platform-reqs && PHPOLYGON_UPDATE_SNAPSHOTS=1 vendor/bin/phpunit tests/Testing/'
```
