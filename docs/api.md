# Read-Only JSON API v1

The read-only tokenized JSON API lets approved members query torrent search results, fetch individual torrent metadata, and list personal bookmarks programmatically (for automation tools such as Prowlarr/Sonarr/Radarr, scripts, or mobile clients).

- **Base URL**: `https://<your-domain>/api/v1`
- **Response Format**: `application/json` with `Cache-Control: private, no-store`
- **Interactive Web Reference**: `/api/`

---

## 1. Obtaining an API Key

1. Sign in and open **Account Settings** (`/accountsettings/`).
2. Submit an **API Key Request** with your application name, reason, and desired scopes (`search`, `torrents`, `bookmarks`).
   - Up to **3 pending** requests are allowed per user at a time.
3. Wait for an authorized staff member to approve the request in the Staff Panel.
4. Once approved, your personal API token is shown in Account Settings (tokens can also be revoked or rotated at any time).

---

## 2. Authentication

Every `/api/v1/*` request requires a valid, active API key. You may supply it in any of the following ways (in order of precedence):

1. **Bearer Token Header (Recommended)**:
   ```http
   Authorization: Bearer <your-api-token>
   ```
2. **Custom Header**:
   ```http
   X-API-Key: <your-api-token>
   ```
3. **Query Parameter** *(avoid in shared logs/histories)*:
   ```text
   ?apikey=<your-api-token>
   ```

Missing credentials return `401 Unauthorized`. Invalid, revoked, or insufficient-scope keys return `403 Forbidden`.

---

## 3. Scopes & Rate Limits

### Scopes
| Scope | Granted Access |
|---|---|
| `search` | `GET /api/v1/search` |
| `torrents` | `GET /api/v1/torrents/{id}` |
| `bookmarks` | `GET /api/v1/bookmarks` |

### Rate Limits
- **60 requests per 60 seconds** per endpoint (`RateLimit(max: 60, window: 60)`).
- Exceeding the limit returns `429 Too Many Requests`.

---

## 4. Endpoints

### `GET /api/v1/search`
Search torrents with pagination and sorting.
- **Required scope**: `search`

**Query Parameters**
| Parameter | Type | Default | Description |
|---|---|---|---|
| `q` | string | `""` | Search query text |
| `category` | integer | `0` | Category ID filter (`0` = all categories) |
| `page` | integer | `1` | 1-based page number (`>= 1`) |
| `limit` | integer | `25` | Results per page (`1`–`50`) |
| `sort` | string | `added` | Sort field (e.g. `added`, `seeders`, `leechers`, `size`) |
| `order` | string | `desc` | Sort direction: `desc` or `asc` |

**Example Response (`200 OK`)**
```json
{
  "ok": true,
  "total": 42,
  "page": 1,
  "limit": 25,
  "items": [
    {
      "id": 123,
      "name": "Example.Release.1080p",
      "category_id": 1,
      "category": "Movies",
      "size": 2147483648,
      "seeders": 14,
      "leechers": 2,
      "added": 1765600000,
      "download_url": "https://example.com/torrent/download/t123/"
    }
  ]
}
```

---

### `GET /api/v1/torrents/{id}`
Retrieve metadata for a single non-deleted torrent.
- **Required scope**: `torrents`
- **Path Parameter**: `id` — positive integer torrent ID.

**Example Response (`200 OK`)**
```json
{
  "ok": true,
  "torrent": {
    "id": 123,
    "name": "Example.Release.1080p",
    "category_id": 1,
    "category": "Movies",
    "size": 2147483648,
    "numfiles": 3,
    "seeders": 14,
    "leechers": 2,
    "views": 180,
    "hits": 45,
    "imdb": "tt1234567",
    "tags": "1080p, x265",
    "added": "2026-12-13 12:00:00",
    "download_url": "https://example.com/torrent/download/t123/"
  }
}
```

---

### `GET /api/v1/bookmarks`
List the authenticated user's bookmarked torrents.
- **Required scope**: `bookmarks`

**Query Parameters**
| Parameter | Type | Default | Description |
|---|---|---|---|
| `page` | integer | `1` | 1-based page number (`>= 1`) |
| `limit` | integer | `25` | Results per page (`1`–`50`) |

**Example Response (`200 OK`)**
```json
{
  "ok": true,
  "total": 5,
  "page": 1,
  "limit": 25,
  "items": [
    {
      "id": 123,
      "name": "Example.Release.1080p",
      "category_id": 1,
      "size": 2147483648,
      "seeders": 14,
      "leechers": 2,
      "added": "2026-12-13 12:00:00",
      "download_url": "https://example.com/torrent/download/t123/"
    }
  ]
}
```

---

## 5. Error Format & Status Codes

Errors return JSON with `"ok": false`:
```json
{
  "ok": false,
  "error": "Invalid, revoked, or insufficient-scope API key."
}
```

| Status | Meaning |
|---|---|
| `200` | Request succeeded |
| `400` | Invalid parameter (e.g. non-positive torrent ID) |
| `401` | Missing API key |
| `403` | Invalid, revoked, or insufficient-scope API key |
| `404` | Torrent or endpoint not found |
| `429` | Rate limit exceeded (60 req / 60s) |
| `503` | Search backend temporarily unavailable |

---

## 6. Quick Code Examples

### `curl`
```bash
curl -sS -H "Authorization: Bearer YOUR_API_TOKEN" \
  "https://example.com/api/v1/search?q=ubuntu&limit=10"
```

### Python (`requests`)
```python
import requests

resp = requests.get(
    "https://example.com/api/v1/torrents/123",
    headers={"Authorization": "Bearer YOUR_API_TOKEN"},
    timeout=10,
)
resp.raise_for_status()
print(resp.json()["torrent"]["name"])
```
