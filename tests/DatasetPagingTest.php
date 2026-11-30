<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use ImageConverter\Client;
use ImageConverter\Config;
use ImageConverter\DTO\ConvertedImage;
use ImageConverter\Exception\ApiException;

/** @param  int|string|null  $total  The `X-Apify-Pagination-Total` header, null to leave it out. */
function pageResponse(int $first, int $count, int|string|null $total = null): Response
{
    $fixture = loadFixture('image_success');
    $items = $count === 0 ? [] : array_map(
        static fn (int $index): array => ['index' => $index] + $fixture,
        range($first, $first + $count - 1),
    );

    return jsonResponse(200, $items, $total === null ? [] : ['X-Apify-Pagination-Total' => (string) $total]);
}

/**
 * @param  array<int, array<string, mixed>>  $history
 * @return list<string> The query of every dataset request.
 */
function pageQueries(array $history): array
{
    $queries = [];

    foreach ($history as $entry) {
        if (str_ends_with($entry['request']->getUri()->getPath(), '/items')) {
            $queries[] = $entry['request']->getUri()->getQuery();
        }
    }

    return $queries;
}

/** @param  list<ConvertedImage>  $images */
function indexes(array $images): array
{
    return array_map(static fn (ConvertedImage $image): int => $image->index, $images);
}

function pageQuery(int $offset): string
{
    return "format=json&offset={$offset}&limit=2000";
}

test('a short first page is the only request', function (int $count, ?int $total) {
    $history = [];
    $client = makeClient([runResponse(), pageResponse(1, $count, $total)], $history);

    expect($client->convert(['https://example.com/a.png']))->toHaveCount($count)
        ->and(pageQueries($history))->toBe([pageQuery(0)]);
})->with([
    'without a total' => [3, null],
    'with a total' => [3, 3],
    'empty' => [0, 0],
    'empty without a total' => [0, null],
]);

test('full pages are followed until a short page', function (?int $total) {
    $history = [];
    $client = makeClient(
        [runResponse(), pageResponse(1, 2000, $total), pageResponse(2001, 2000, $total), pageResponse(4001, 5, $total)],
        $history,
    );

    expect(indexes($client->convert(['https://example.com/a.png'])))->toBe(range(1, 4005))
        ->and(pageQueries($history))->toBe([pageQuery(0), pageQuery(2000), pageQuery(4000)]);
})->with([null, 4005]);

test('a full last page is confirmed by an empty page, also when the total lags behind', function (?int $total) {
    $history = [];
    $client = makeClient([runResponse(), pageResponse(1, 2000, $total), pageResponse(2001, 0, $total)], $history);

    expect($client->convert(['https://example.com/a.png']))->toHaveCount(2000)
        ->and(pageQueries($history))->toBe([pageQuery(0), pageQuery(2000)]);
})->with([null, 2000, 400]);

test('rows beyond a total that lags behind are not lost after a full page', function () {
    $client = makeClient([runResponse(), pageResponse(1, 2000, 2000), pageResponse(2001, 2, 2000)]);

    expect($client->convert(['https://example.com/a.png']))->toHaveCount(2002);
});

test('short and empty pages below the total do not end the reading and offsets move by the page size', function () {
    $history = [];
    $client = makeClient(
        [runResponse(), pageResponse(1, 1998, 6001), pageResponse(2001, 0, 6001), pageResponse(4001, 2000, 6001),
            pageResponse(6001, 1, 6001)],
        $history,
    );

    expect(indexes($client->convert(['https://example.com/a.png'])))
        ->toBe([...range(1, 1998), ...range(4001, 6001)])
        ->and(pageQueries($history))->toBe([pageQuery(0), pageQuery(2000), pageQuery(4000), pageQuery(6000)]);
});

test('a short page ending at the total or with an unreadable total ends the reading', function (string $total) {
    $history = [];
    $client = makeClient([runResponse(), pageResponse(1, 2, $total)], $history);

    expect($client->convert(['https://example.com/a.png']))->toHaveCount(2)
        ->and($history)->toHaveCount(2);
})->with(['2000', '', 'many', '-1']);

test('a failed page is retried at the same offset without duplicates', function () {
    $history = [];
    $client = makeClient(
        [runResponse(), pageResponse(1, 2000), new Response(503), pageResponse(2001, 1)],
        $history,
        new Config,
    );

    expect(indexes($client->convert(['https://example.com/a.png'])))->toBe(range(1, 2001))
        ->and(pageQueries($history))->toBe([pageQuery(0), pageQuery(2000), pageQuery(2000)]);
});

test('a later page that fails throws instead of returning part of the rows', function () {
    $client = makeClient([runResponse(), pageResponse(1, 2000), new Response(500)]);

    expect(fn () => $client->convert(['https://example.com/a.png']))
        ->toThrow(ApiException::class, 'status 500');
});

test('results read all pages', function () {
    $history = [];
    $client = makeClient(
        [handleResponse(), actorResponse(), pageResponse(1, 2000, 2001), pageResponse(2001, 1, 2001)],
        $history,
    );

    expect($client->results('run1'))->toHaveCount(2001)
        ->and(pageQueries($history))->toBe([pageQuery(0), pageQuery(2000)]);
});

test('an invalid item on a later page is named by its position in the dataset', function () {
    $client = makeClient([runResponse(), pageResponse(1, 2000), jsonResponse(200, [['index' => 'x']])]);

    expect(fn () => $client->convert(['https://example.com/a.png']))
        ->toThrow(ApiException::class, 'Invalid dataset item at index 2000');
});

test('no further page is requested once the deadline has passed', function () {
    $history = [];
    $client = makeClient([pageResponse(1, 2000)], $history);
    $fetch = new ReflectionMethod(Client::class, 'fetchImages');

    expect(fn () => $fetch->invoke($client, 'ds1', microtime(true) - 1))
        ->toThrow(ApiException::class, 'did not finish in time')
        ->and($history)->toHaveCount(1);
});
