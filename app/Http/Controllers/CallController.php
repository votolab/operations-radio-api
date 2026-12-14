<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CallController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $collection = trim((string) $request->query('collection', ''));
        $normalizedCollection = strtolower($collection);
        $channelParam = $request->query('channel');
        $typeParam = $request->query('type');
        $cursor = $request->query('cursor');
        $maxPageSize = (int) config('app.api_max_page_size', 10);
        $maxPageSize = $maxPageSize > 0 ? $maxPageSize : 10;
        $requestedLimit = $request->query('limit');
        $limit = is_numeric($requestedLimit) ? (int) $requestedLimit : $maxPageSize;
        if ($limit < 1) {
            $limit = $maxPageSize;
        }
        if ($limit > $maxPageSize) {
            $limit = $maxPageSize;
        }
        $connection = $this->ensureWorkerConnection();

        if (empty($collection)) {
            return response()->json([
                'error' => 'collection is required',
            ], 422);
        }

        $requestedTypes = collect(
            is_array($typeParam)
                ? $typeParam
                : ($typeParam === null ? [] : explode(',', (string) $typeParam))
        )
            ->map(static fn ($type) => strtolower(trim((string) $type)))
            ->filter(static fn ($type) => $type !== '')
            ->unique()
            ->values();

        if ($requestedTypes->isEmpty()) {
            $requestedTypes = collect(['text']);
        }

        $allowedTypes = collect(['text', 'json', 'html']);
        $invalidTypes = $requestedTypes->diff($allowedTypes)->values()->all();

        if (! empty($invalidTypes)) {
            return response()->json([
                'error' => 'invalid type',
                'message' => 'Unknown transcription type(s): '.implode(', ', $invalidTypes),
                'invalid_types' => $invalidTypes,
            ], 422);
        }

        $typeSelections = $requestedTypes->values()->all();
        $includeText = in_array('text', $typeSelections, true);
        $includeJson = in_array('json', $typeSelections, true);
        $includeHtml = in_array('html', $typeSelections, true);

        $collectionExists = DB::connection($connection)
            ->table('sources')
            ->whereRaw('LOWER(collection_tag) = ?', [$normalizedCollection])
            ->exists();

        if (! $collectionExists) {
            return response()->json([
                'error' => 'not a valid collection',
            ], 404);
        }

        $channelFilters = collect(
            is_array($channelParam)
                ? $channelParam
                : ($channelParam === null ? [] : explode(',', (string) $channelParam))
        )
            ->map(static fn ($channel) => trim((string) $channel))
            ->filter(static fn ($channel) => $channel !== '')
            ->map(static fn ($channel) => strtolower($channel))
            ->unique()
            ->values()
            ->all();

        if (! empty($channelFilters)) {
            $existingChannels = DB::connection($connection)
                ->table('sources')
                ->whereRaw('LOWER(collection_tag) = ?', [$normalizedCollection])
                ->whereIn(DB::raw('LOWER(channel_tag)'), $channelFilters)
                ->selectRaw('LOWER(channel_tag) as channel_tag')
                ->pluck('channel_tag')
                ->unique()
                ->values()
                ->all();

            $invalidChannels = array_values(array_diff($channelFilters, $existingChannels));

            if (! empty($invalidChannels)) {
                return response()->json([
                    'error' => 'invalid channel',
                    'message' => 'Unknown channel tag(s): '.implode(', ', $invalidChannels),
                    'invalid_channels' => $invalidChannels,
                ], 422);
            }
        }

        // Limit and order audio rows before any transcript work for better performance.
        $audioQuery = DB::connection($connection)
            ->table('audio')
            ->select([
                'audio.id',
                'audio.created_at',
                'audio.audio_start_ts',
                'sources.collection_tag as collection',
                'sources.channel_tag as channel',
            ])
            ->join('sources', 'sources.id', '=', 'audio.source_id')
            ->whereNull('audio.archived_at')
            ->whereRaw('LOWER(sources.collection_tag) = ?', [$normalizedCollection]);

        if (! empty($channelFilters)) {
            $audioQuery->whereIn(DB::raw('LOWER(sources.channel_tag)'), $channelFilters);
        }

        $audioPaginator = $audioQuery
            ->orderByDesc('audio.created_at')
            ->orderByDesc('audio.id')
            ->cursorPaginate($limit, ['*'], 'cursor', is_string($cursor) ? $cursor : null);

        $audioItems = collect($audioPaginator->items());
        $audioIds = $audioItems->pluck('id')->values()->all();
        $latestTranscriptsByAudioId = $this->getLatestTranscriptsByAudioId(
            $connection,
            $audioIds,
            $includeText,
            $includeJson,
            $includeHtml,
        );

        $calls = $audioItems
            ->map(function ($row) use ($latestTranscriptsByAudioId) {
                $transcript = $latestTranscriptsByAudioId[$row->id] ?? null;
                $call = [
                    'id' => $row->id,
                    'created_at' => $row->created_at,
                    'call_start_time' => $row->audio_start_ts,
                    'collection' => $row->collection,
                    'channel' => $row->channel,
                    'transcription_ready' => $transcript !== null && !empty($transcript->id),
                ];

                // Add transcription columns at the end
                if ($transcript !== null) {
                    if (property_exists($transcript, 'text')) {
                        $call['transcription_text'] = $transcript->text;
                    }
                    if (property_exists($transcript, 'json')) {
                        $call['transcription_json'] = $transcript->json;
                    }
                    if (property_exists($transcript, 'html')) {
                        $call['transcription_html'] = $transcript->html;
                    }
                }

                return (object) $call;
            })
            ->values();

        $nextCursor = $this->encodeCursor($audioPaginator->nextCursor());

        return response()->json([
            'data' => $calls,
            'limit' => $limit,
            'has_more' => $audioPaginator->hasMorePages(),
            'next_cursor' => $nextCursor,
            'links' => [
                'next' => $this->buildNextLink($request, $nextCursor, $limit),
            ],
        ]);
    }

    /**
     * @return BinaryFileResponse|JsonResponse
     */
    public function downloadAudio(string $callId)
    {
        $audioId = $this->parseAudioId($callId);

        if ($audioId === null) {
            return $this->audioNotFoundResponse();
        }

        $connection = $this->ensureWorkerConnection();

        $audio = DB::connection($connection)
            ->table('audio')
            ->select(['id', 'storage_path'])
            ->whereNull('archived_at')
            ->where('id', $audioId)
            ->first();

        if ($audio === null || empty($audio->storage_path)) {
            return $this->audioNotFoundResponse();
        }

        $mediaRoot = $this->resolveMediaRoot();

        if ($mediaRoot === null) {
            return response()->json([
                'error' => 'media root misconfigured',
            ], 500);
        }

        $fullPath = $this->joinMediaPath($mediaRoot, (string) $audio->storage_path);

        if (! is_file($fullPath)) {
            return $this->audioNotFoundResponse();
        }

        $resolvedFile = realpath($fullPath);

        if ($resolvedFile === false || ! $this->pathWithinRoot($resolvedFile, $mediaRoot)) {
            return $this->audioNotFoundResponse();
        }

        $mimeType = mime_content_type($resolvedFile) ?: 'application/octet-stream';
        $fileName = basename($resolvedFile);

        return response()->download($resolvedFile, $fileName, [
            'Content-Type' => $mimeType,
        ]);
    }

    private function audioNotFoundResponse(): JsonResponse
    {
        return response()->json([
            'error' => 'not found',
        ], 404);
    }

    private function parseAudioId(string $callId): ?int
    {
        $normalized = trim($callId);

        if ($normalized === '' || ! ctype_digit($normalized)) {
            return null;
        }

        return (int) $normalized;
    }

    private function resolveMediaRoot(): ?string
    {
        $mediaRoot = config('media.root');

        if (! is_string($mediaRoot) || trim($mediaRoot) === '') {
            return null;
        }

        $resolved = realpath($mediaRoot);

        if ($resolved === false || ! is_dir($resolved)) {
            return null;
        }

        return rtrim($resolved, DIRECTORY_SEPARATOR);
    }

    private function joinMediaPath(string $mediaRoot, string $storagePath): string
    {
        return $mediaRoot.DIRECTORY_SEPARATOR.ltrim($storagePath, DIRECTORY_SEPARATOR);
    }

    private function pathWithinRoot(string $path, string $mediaRoot): bool
    {
        $normalizedRoot = rtrim($mediaRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($path, $normalizedRoot);
    }

    private function getLatestTranscriptsByAudioId(
        string $connection,
        array $audioIds,
        bool $includeText,
        bool $includeJson,
        bool $includeHtml,
    ): array {
        if (empty($audioIds)) {
            return [];
        }

        $latestVersionPerAudio = DB::connection($connection)
            ->table('transcripts')
            ->select([
                'audio_id',
                DB::raw('MAX(version_no) as max_version_no'),
            ])
            ->whereIn('audio_id', $audioIds)
            ->whereNull('deleted_at')
            ->groupBy('audio_id');

        $select = [
            't.audio_id',
            't.id',
        ];
        if ($includeText) {
            $select[] = 't.text';
        }
        if ($includeJson) {
            $select[] = 't.json';
        }
        if ($includeHtml) {
            $select[] = 't.html';
        }

        return DB::connection($connection)
            ->table('transcripts as t')
            ->joinSub($latestVersionPerAudio, 'latest', function ($join) {
                $join->on('t.audio_id', '=', 'latest.audio_id')
                    ->on('t.version_no', '=', 'latest.max_version_no');
            })
            ->select($select)
            ->get()
            ->keyBy('audio_id')
            ->all();
    }

    private function encodeCursor(mixed $cursor): ?string
    {
        if ($cursor === null) {
            return null;
        }

        if (is_string($cursor)) {
            return $cursor;
        }

        if (is_object($cursor) && method_exists($cursor, 'encode')) {
            /** @var object $cursor */
            return $cursor->encode();
        }

        return (string) $cursor;
    }

    private function buildNextLink(Request $request, ?string $nextCursor, int $limit): ?string
    {
        if ($nextCursor === null || $nextCursor === '') {
            return null;
        }

        // Prefer explicit APP_URL / app_url from environment, then config('app.url'),
        // and only fall back to the request host as a last resort.
        $envUrl = env('APP_URL') ?: env('app_url') ?: config('app.url', '');
        $base = rtrim((string) $envUrl, '/');
        if ($base === '') {
            $base = $request->getSchemeAndHttpHost();
        }

        $query = $request->query();
        $query['limit'] = $limit;
        $query['cursor'] = $nextCursor;

        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $path = '/'.ltrim($request->path(), '/');

        return $base.$path.($queryString !== '' ? ('?'.$queryString) : '');
    }

    private function ensureWorkerConnection(): string
    {
        $connection = 'or_worker';
        $existing = config("database.connections.{$connection}");

        if (! $existing || empty($existing['username']) || empty($existing['database'])) {
            $built = [
                'driver' => env('DB_OR_WORKER_CONNECTION', 'mariadb'),
                'url' => env('DB_OR_WORKER_URL'),
                'host' => env('DB_OR_WORKER_HOST', '127.0.0.1'),
                'port' => env('DB_OR_WORKER_PORT', '3306'),
                'database' => env('DB_OR_WORKER_DATABASE'),
                'username' => env('DB_OR_WORKER_USERNAME'),
                'password' => env('DB_OR_WORKER_PASSWORD'),
                'unix_socket' => env('DB_OR_WORKER_SOCKET', ''),
                'charset' => env('DB_OR_WORKER_CHARSET', 'utf8mb4'),
                'collation' => env('DB_OR_WORKER_COLLATION', 'utf8mb4_unicode_ci'),
                'prefix' => '',
                'prefix_indexes' => true,
                'strict' => true,
                'engine' => null,
                'options' => extension_loaded('pdo_mysql') ? array_filter([
                    \PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                ]) : [],
            ];

            config(["database.connections.{$connection}" => $built]);
            DB::purge($connection);
        }

        DB::reconnect($connection);

        return $connection;
    }
}
