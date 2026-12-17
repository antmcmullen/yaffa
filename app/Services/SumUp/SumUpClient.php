<?php

namespace App\Services\SumUp;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Read-only client for the SumUp REST API, authenticated with the merchant's own secret API key
 * (SumUp dashboard: Settings > For Developers > Toolkit > API Keys). It never writes to SumUp.
 */
class SumUpClient
{
    public const string BASE_URL = 'https://api.sumup.com';

    private const int PAGE_SIZE = 100;

    private const int MAX_PAGES = 200;

    public function __construct(private readonly string $apiKey)
    {
    }

    /**
     * The merchant profile the key belongs to: ['merchant_code' => ..., 'name' => ...].
     *
     * @return array{merchant_code: string|null, name: string|null}
     */
    public function merchant(): array
    {
        $profile = $this->get('/v0.1/me')['merchant_profile'] ?? [];

        return [
            'merchant_code' => isset($profile['merchant_code']) ? (string) $profile['merchant_code'] : null,
            'name' => isset($profile['company_name']) ? (string) $profile['company_name'] : null,
        ];
    }

    /**
     * Every transaction created at or after $from and before $to, oldest first, across all pages.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $merchantCode, CarbonInterface $from, CarbonInterface $to): array
    {
        $path = '/v2.1/merchants/' . rawurlencode($merchantCode) . '/transactions/history';
        $query = [
            'order' => 'ascending',
            'limit' => self::PAGE_SIZE,
            'oldest_time' => $from->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'newest_time' => $to->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];

        $items = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->get($path, $query);
            foreach ($response['items'] ?? [] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $next = $this->nextQuery($response['links'] ?? []);
            if ($next === null || ($response['items'] ?? []) === []) {
                return $items;
            }
            $query = $next;
        }

        throw new SumUpException(__('SumUp returned more pages than expected. Import a shorter period.'));
    }

    /**
     * One transaction with its products, fee and events.
     *
     * @return array<string, mixed>
     */
    public function transaction(string $merchantCode, string $id): array
    {
        return $this->get('/v2.1/merchants/' . rawurlencode($merchantCode) . '/transactions', ['id' => $id]);
    }

    /**
     * The query of the "next" pagination link, which SumUp gives as a query string to reuse as is.
     *
     * @param  mixed  $links
     * @return array<string, string>|null
     */
    private function nextQuery(mixed $links): ?array
    {
        if (! is_array($links)) {
            return null;
        }

        foreach ($links as $link) {
            if (is_array($link) && ($link['rel'] ?? null) === 'next' && is_string($link['href'] ?? null)) {
                $href = $link['href'];
                $queryString = str_contains($href, '?') ? (string) parse_url($href, PHP_URL_QUERY) : $href;
                parse_str($queryString, $query);

                /** @var array<string, string> $query */
                return $query === [] ? null : $query;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        try {
            $response = $this->request()->get($path, $query);
        } catch (ConnectionException) {
            throw new SumUpException(__('SumUp could not be reached. Try again later.'));
        } catch (RequestException $exception) {
            $response = $exception->response;
        }

        if ($response->failed()) {
            throw new SumUpException($this->failureMessage($response));
        }

        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function failureMessage(Response $response): string
    {
        return match (true) {
            $response->status() === 401 => __('SumUp did not accept the API key.'),
            $response->status() === 403 => __('The SumUp API key cannot read this merchant account.'),
            $response->status() === 404 => __('SumUp does not know this merchant code.'),
            $response->status() === 429 => __('SumUp is limiting requests. Try again later.'),
            default => __('SumUp answered with an error (HTTP :status).', ['status' => $response->status()]),
        };
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->timeout(30)
            ->retry(3, 2000, fn ($exception) => $exception instanceof RequestException
                && in_array($exception->response->status(), [429, 500, 502, 503, 504], true), throw: false);
    }
}
