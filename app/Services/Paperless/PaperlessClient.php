<?php

namespace App\Services\Paperless;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Client for the Paperless NGX REST API (token auth). It reads documents, custom fields and tags;
 * the only writes are bulk edits (see bulkEdit()), used by the auditor's Paperless sync.
 *
 * Documents are returned as plain arrays:
 * ['id', 'title', 'document_type', 'correspondent', 'storage_path', 'created' (Y-m-d),
 *  'tags' => list<int>, 'custom_fields' => [fieldId => value], 'content'].
 */
class PaperlessClient
{
    private const PAGE_SIZE = 100;

    private const MAX_PAGES = 100;

    private const DOCUMENT_FIELDS = 'id,title,document_type,correspondent,storage_path,created,tags,custom_fields';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token,
        private readonly bool $verifySsl = true,
    ) {
    }

    /**
     * Every document matching the filters, across all pages.
     *
     * @param  array<string, scalar>  $filters  Paperless query filters, e.g. ['storage_path__id' => 11]
     * @return list<array<string, mixed>>
     */
    public function documents(array $filters = [], bool $withContent = false): array
    {
        $fields = self::DOCUMENT_FIELDS . ($withContent ? ',content' : '');
        $documents = [];

        // Pages are requested by number instead of following "next": Paperless behind a proxy
        // can return "next" links with the wrong scheme or host.
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->get('documents/', [
                ...$filters,
                'fields' => $fields,
                'page_size' => self::PAGE_SIZE,
                'page' => $page,
                'ordering' => 'id',
            ]);

            foreach ($response['results'] ?? [] as $document) {
                $documents[] = $this->normaliseDocument($document);
            }

            if (empty($response['next'])) {
                break;
            }
        }

        return $documents;
    }

    /**
     * Custom field definitions: id => ['name' => string, 'data_type' => string, 'options' => [optionId => label]].
     *
     * @return array<int, array{name: string, data_type: string, options: array<string, string>}>
     */
    public function customFields(): array
    {
        $fields = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->get('custom_fields/', ['page_size' => self::PAGE_SIZE, 'page' => $page]);

            foreach ($response['results'] ?? [] as $field) {
                $options = [];
                foreach ($field['extra_data']['select_options'] ?? [] as $option) {
                    if (is_array($option)) {
                        $options[(string) $option['id']] = mb_trim((string) $option['label']);
                    }
                }

                $fields[(int) $field['id']] = [
                    'name' => (string) $field['name'],
                    'data_type' => (string) ($field['data_type'] ?? ''),
                    'options' => $options,
                ];
            }

            if (empty($response['next'])) {
                break;
            }
        }

        return $fields;
    }

    /**
     * Tags visible to the token: id => ['name' => string, 'is_inbox_tag' => bool].
     *
     * @return array<int, array{name: string, is_inbox_tag: bool}>
     */
    public function tags(): array
    {
        $tags = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->get('tags/', ['page_size' => self::PAGE_SIZE, 'page' => $page]);

            foreach ($response['results'] ?? [] as $tag) {
                $tags[(int) $tag['id']] = [
                    'name' => (string) $tag['name'],
                    'is_inbox_tag' => (bool) ($tag['is_inbox_tag'] ?? false),
                ];
            }

            if (empty($response['next'])) {
                break;
            }
        }

        return $tags;
    }

    /**
     * Every row of a simple Paperless list endpoint (storage_paths/, document_types/, ...), as
     * [id => ['name' => string, 'document_count' => int|null]].
     *
     * @return array<int, array{name: string, document_count: int|null}>
     */
    public function listNamed(string $path): array
    {
        $rows = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->get($path, ['page_size' => self::PAGE_SIZE, 'page' => $page]);

            foreach ($response['results'] ?? [] as $row) {
                $rows[(int) $row['id']] = [
                    'name' => (string) $row['name'],
                    'document_count' => isset($row['document_count']) ? (int) $row['document_count'] : null,
                ];
            }

            if (empty($response['next'])) {
                break;
            }
        }

        return $rows;
    }

    /**
     * How many documents match the filters.
     *
     * @param  array<string, scalar>  $filters
     */
    public function countDocuments(array $filters = []): int
    {
        return (int) ($this->get('documents/', [...$filters, 'fields' => 'id', 'page_size' => 1])['count'] ?? 0);
    }

    /**
     * The token's Paperless user name and permission codes.
     *
     * @return array{username: string, permissions: list<string>}
     */
    public function currentUser(): array
    {
        $settings = $this->get('ui_settings/', []);

        return [
            'username' => (string) ($settings['user']['username'] ?? ''),
            'permissions' => array_values(array_map('strval', $settings['permissions'] ?? [])),
        ];
    }

    /**
     * Apply one bulk edit to documents, e.g. method "remove_tag" with ['tag' => 4], or
     * "modify_custom_fields" with ['add_custom_fields' => [fieldId => value], 'remove_custom_fields' => []].
     *
     * @param  list<int>  $documentIds
     * @param  array<string, mixed>  $parameters
     */
    public function bulkEdit(array $documentIds, string $method, array $parameters): void
    {
        if ($documentIds === []) {
            return;
        }

        try {
            $response = $this->request()
                ->asJson()
                ->post($this->url('documents/bulk_edit/'), [
                    'documents' => $documentIds,
                    'method' => $method,
                    'parameters' => (object) $parameters,
                ]);
        } catch (ConnectionException $e) {
            throw new PaperlessException('Paperless could not be reached: ' . $e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new PaperlessException("Paperless refused the bulk edit {$method} (HTTP {$response->status()}): " . mb_substr($response->body(), 0, 300));
        }
    }

    /**
     * Link to a document in the Paperless web UI.
     */
    public static function documentUrl(string $baseUrl, int $documentId): string
    {
        return mb_rtrim($baseUrl, '/') . "/documents/{$documentId}/details";
    }

    /**
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query): array
    {
        try {
            $response = $this->request()->get($this->url($path), $query);
        } catch (ConnectionException $e) {
            throw new PaperlessException('Paperless could not be reached: ' . $e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new PaperlessException("Paperless returned HTTP {$response->status()} for {$path}.");
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new PaperlessException("Paperless returned an unexpected response for {$path}.");
        }

        return $json;
    }

    private function request(): PendingRequest
    {
        return Http::withHeaders([
            'Authorization' => 'Token ' . $this->token,
            'Accept' => 'application/json; version=9',
        ])
            ->withOptions(['verify' => $this->verifySsl])
            ->timeout(30);
    }

    private function url(string $path): string
    {
        return mb_rtrim($this->baseUrl, '/') . '/api/' . $path;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function normaliseDocument(array $document): array
    {
        $customFields = [];
        foreach ($document['custom_fields'] ?? [] as $field) {
            $customFields[(int) $field['field']] = $field['value'] ?? null;
        }

        return [
            'id' => (int) $document['id'],
            'title' => (string) ($document['title'] ?? ''),
            'document_type' => isset($document['document_type']) ? (int) $document['document_type'] : null,
            'correspondent' => isset($document['correspondent']) ? (int) $document['correspondent'] : null,
            'storage_path' => isset($document['storage_path']) ? (int) $document['storage_path'] : null,
            'created' => mb_substr((string) ($document['created'] ?? ''), 0, 10),
            'tags' => array_map('intval', $document['tags'] ?? []),
            'custom_fields' => $customFields,
            'content' => (string) ($document['content'] ?? ''),
        ];
    }
}
