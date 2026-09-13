# Material-ID AI rendering engine

PHP + HTML app that turns **color-ID 3D stills** into photoreal images via the **OpenAI Images API**. It does **not** embed ChatGPT. Marker colors are detected **in PHP** (exact RGB), then compiled into lighting / material / geometry instructions.

Dev hostname: **`http://render.test`**

The last turn of the source ChatGPT share was empty; this app follows the architecture and rule table from that conversation, not an unpublished PHP snippet.

## Flow

1. Upload a SketchUp/CAD/render still.
2. PHP scans pixels for configured RGB markers and writes masks.
3. The prompt compiler turns detections + UI parameters into instructions.
4. The app sends the still + mask overlay + instructions to OpenAI `images/edits`.
5. The result is shown and saved under `storage/outputs/`.

## Marker table (default)

Configured in [`config/render-rules.json`](config/render-rules.json):

| Marker | Meaning |
|---|---|
| `RGB(0,0,100)` | White LED emitter (falloff, bloom, bounce) |
| `RGB(255,0,255)` | Transparent acrylic |
| `RGB(0,255,0)` | Glass |
| `RGB(255,0,0)` | Chrome / polished metal |
| `RGB(0,255,255)` | Remove / transparent |
| `RGB(255,255,0)` | Matte painted metal |

Detection is exact RGB by default (`match.tolerance: 0`). Do not rely on the image model to “see” those values.

## Requirements

- PHP 8.2+ with extensions: `gd`, `curl`, `mbstring`
- Caddy **or** nginx/Apache + PHP-FPM (examples in `deploy/`)
- An OpenAI API key for the photoreal pass (detection works without one)

## Setup for `render.test`

```bash
cd render-engine
cp .env.example .env
# edit .env and set OPENAI_API_KEY=sk-...
chmod +x bin/serve.sh
./bin/serve.sh
```

`bin/serve.sh` will:

1. Add `127.0.0.1 render.test` to `/etc/hosts` if missing (uses `sudo`).
2. Create `.env` from the example if needed.
3. Generate `fixtures/sample-markers.png`.
4. Start PHP’s built-in server on `127.0.0.1:8088`.
5. Start Caddy on **port 80** for `http://render.test` (uses `sudo`).

Then open **http://render.test**

Manual pieces if you do not use the script:

```bash
echo '127.0.0.1 render.test' | sudo tee -a /etc/hosts
php -S 127.0.0.1:8088 -t public public/router.php
sudo caddy run --config Caddyfile --adapter caddyfile
```

### nginx / Apache instead of Caddy

- nginx: copy [`deploy/nginx-render.test.conf`](deploy/nginx-render.test.conf), set `root` to this app’s `public/` directory, enable the site, reload nginx. Needs `php-fpm`.
- Apache: copy [`deploy/apache-render.test.conf`](deploy/apache-render.test.conf), enable `rewrite` / `php`, reload.

Also keep the `/etc/hosts` line above.

## Tests (no API key)

```bash
php tests/MarkerDetectorTest.php
php bin/make-sample.php
```

## Layout

```
render-engine/
  config/render-rules.json   # editable material-ID table
  public/                    # web root
  src/                       # detector, compiler, OpenAI client
  storage/                   # uploads, masks, outputs (not secrets)
  .env                       # local secrets — never commit
```

`.env` is gitignored. Never put `OPENAI_API_KEY` in the repo.
