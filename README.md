# Operations Radio API

All endpoints respond with JSON and require authenticated access.

## Base URL & Versioning

- Base URL: `https://api.votolab.com`
- Current version prefix: `/or/v1`

Every example below uses the fully qualified URL so you can copy commands directly.

## Authentication

- Supply an `Authorization: Bearer <token>` header on every request.
- Tokens are provisioned in the Somerville OpsRadio portal under **Settings → API Keys** (`https://somerville.votolab.com`).
- Tokens map to API-specific roles. Requests with a missing or invalid token receive `401 Unauthorized` with an `unauthorized` error payload.

## Endpoint Summary

| Method | Path | Description |
| --- | --- | --- |
| GET | `https://api.votolab.com/or/v1/calls` | List the most recent calls in a collection, optionally filtering channels and transcription formats. |
| GET | `https://api.votolab.com/or/v1/calls/{call_id}/audio` | Download the raw audio file for a specific call returned by the calls feed. |



## Calls Feed

```
GET https://api.votolab.com/or/v1/calls?collection={collection_tag}
```

Returns the latest calls first with cursor-based pagination. 

### Query Parameters

| Name | Type | Required | Description |
| --- | --- | --- | --- |
| `collection` | string | Yes | Requests without this field return `422` with `collection is required`. Only `somerville` is currently accepted. |
| `channel` | string, comma-separated list, or repeated parameter | No | Limits results to specific channel. Allowed values: `spd`, `sfd`, `sfdch2`. Unknown channels return `422` with `invalid channel`. Omit to see every channel. |
| `type` | string, comma-separated list, or repeated parameter | No | Controls which transcript formats are returned per call. Valid values are `text`, `json`, `html`. Defaults to `text` when omitted. Invalid values return `422` with `invalid type`. |
| `limit` | integer | No | Page size (newest first). Minimum `1`, maximum equals the server-side configured max. Larger requests are clamped to that max. |
| `cursor` | opaque string | No | Cursor returned by the previous page. When omitted, the first page (latest calls) is returned. |

Notes:

- Pass repeated parameters (`?type=text&type=json`) or comma-separated lists (`?type=text,json`); both forms are accepted for `type` and `channel`.
- Only transcript fields requested via `type` are included in the payload, reducing response size when you only need summaries.

### Successful Response

```json
{
	"data": [
		{
			"id": 49321,
			"created_at": "2026-02-16T22:13:07Z",
			"call_start_time": "2026-02-16T22:12:44Z",
			"collection": "somerville",
			"channel": "sfd",
			"transcription_ready": true,
			"transcription_text": "Officer reports cleared scene.",
			"transcription_json": "{\"utterances\":[...]}"
		}
	],
	"limit": 5,
	"has_more": true,
	"next_cursor": "eyJpZCI6NDkyNzMsImMiOiIyMDI2LTAyLTE2V...",
	"links": {
		"next": "https://api.votolab.com/or/v1/calls?collection=somerville&limit=5&cursor=eyJpZCI6..."
	}
}
```

Field reference:

- `id`: Internal audio row identifier.
- `created_at`: Ingest timestamp (EST) when the call was stored.
- `call_start_time`: Original start timestamp (EST) reported by the radio recorder.
- `collection` / `channel`: Echo of the filters applied so you can correlate cross-page.
- `transcription_ready`: `true` when a transcript record exists for the call.  If false, the audio may still be transcribing.
- `transcription_text` / `transcription_json` / `transcription_html`: Included only when the value was requested via the `type` parameter and exists for the latest transcript version of that call.
- `limit`: Effective limit applied after clamping.
- `has_more`: Indicates whether another page is available.
- `next_cursor`: Opaque cursor token to pass back as `cursor`.
- `links.next`: Fully-qualified URL for the next page (auto-generated with the current query parameters and clamped limit). Null when `has_more` is `false`.

### Pagination & Ordering

- Calls are sorted by `created_at` (descending) and tie-broken by `id`, ensuring stable cursor pagination.
- The `limit` you request is stored in the `links.next` URL to keep page sizes consistent.

### Sample cURL

```bash
curl \
	-H "Authorization: Bearer YOUR_TOKEN_FROM_SETTINGS" \
	"https://api.votolab.com/or/v1/calls?collection=somerville&type=text,json&limit=5"
```

Replace `YOUR_TOKEN_FROM_SETTINGS` with the key copied from **Settings → API Keys** inside `somerville.votolab.com`.

### Error Payloads

| HTTP Status | When it happens | Example body |
| --- | --- | --- |
| 401 | Missing or invalid bearer token | `{ "error": "unauthorized", "message": "Invalid API token." }` |
| 404 | Unknown `collection` | `{ "error": "not a valid collection" }` |
| 422 | Missing required params or invalid filters | `{ "error": "invalid type", "message": "Unknown transcription type(s): foo" }` |

Errors always include an `error` code and, when useful, an explanatory `message` plus additional context such as `invalid_types` or `invalid_channels`.

## Call Audio Download

```
GET https://api.votolab.com/or/v1/calls/{call_id}/audio
```

Retrieves the binary audio file associated with a single call. The `call_id` path variable matches the `id` field returned by the `/or/v1/calls` listing endpoint.

### Path Parameters

| Name | Type | Required | Description |
| --- | --- | --- | --- |
| `call_id` | integer | Yes | Identifier of the call/audio row. Use the `id` from the calls feed response. |

### Behavior

- Successful requests return `200 OK` with the audio stream as an attachment. `Content-Type` reflects the detected media type (MP3, WAV, etc.) and `Content-Disposition` includes the original filename.
- Requests must include the same `Authorization: Bearer <token>` header as other endpoints.
- A `404` response is returned when the ID is unknown or when the referenced audio file no longer exists on disk.
- Invalid or missing tokens result in `401 unauthorized`.

### Sample cURL

```bash
curl \
	-H "Authorization: Bearer YOUR_TOKEN_FROM_SETTINGS" \
	-o call-49321.wav \
	"https://api.votolab.com/or/v1/calls/49321/audio"
```

Replace `49321` with the `id` received from the calls feed.

