<?php

declare(strict_types=1);

use Prism\ProviderWatch\Diff\Change;
use Prism\ProviderWatch\Diff\ChangeType;
use Prism\ProviderWatch\Diff\DriftReport;
use Prism\ProviderWatch\Dispatch\AgentInboxDispatcher;
use Prism\ProviderWatch\Http\Http;
use Prism\ProviderWatch\Http\HttpResponse;

function inboxHttp(HttpResponse $answer): Http
{
    return new class($answer) implements Http
    {
        /** @var list<array{string, array<string, mixed>, array<string, string>}> */
        public array $sent = [];

        public function __construct(private readonly HttpResponse $answer) {}

        public function get(string $url, array $headers = []): HttpResponse
        {
            throw new LogicException('The inbox is only posted to.');
        }

        public function post(string $url, string $body, array $headers = []): HttpResponse
        {
            $this->sent[] = [$url, json_decode($body, true, flags: JSON_THROW_ON_ERROR), $headers];

            return $this->answer;
        }
    };
}

function inboxDrift(int $changes = 1): DriftReport
{
    return new DriftReport(array_map(
        fn (int $i): Change => new Change('openai', 'openapi-spec', ChangeType::Added, "Änderung {$i} ".str_repeat('é', 40)),
        range(1, $changes),
    ));
}

it('posts the drift to the app inbox with the token in the header only', function () {
    $http = inboxHttp(new HttpResponse(200, '{"ok":true}'));

    $lines = (new AgentInboxDispatcher($http, 'prism@prism', true, 'http://genie.test/', 'secret-token'))->dispatch(inboxDrift());

    [$url, $body, $headers] = $http->sent[0];
    expect($http->sent)->toHaveCount(1)
        ->and($url)->toBe('http://genie.test/v1/inbox')
        ->and($headers['Authorization'])->toBe('Bearer secret-token')
        ->and(array_keys($body))->toBe(['to', 'subject', 'body', 'level'])
        ->and($body['to'])->toBe('prism@prism')
        ->and($body['body'])->toContain('Änderung 1')
        ->and((string) json_encode($body))->not->toContain('secret-token')
        ->and($lines)->toBe(['AgentInbox: drift sent to prism@prism.']);
});

it('keeps a large report within the limits of the inbox', function () {
    $http = inboxHttp(new HttpResponse(200, '{}'));

    (new AgentInboxDispatcher($http, 'prism@prism', true, 'http://genie.test', 't'))->dispatch(inboxDrift(400));

    $body = $http->sent[0][1];
    expect(strlen($body['body']))->toBeLessThanOrEqual(8000)->toBeGreaterThan(7000)
        ->and(mb_check_encoding($body['body'], 'UTF-8'))->toBeTrue()
        ->and(mb_strlen($body['subject']))->toBeLessThanOrEqual(120);
});

it('reports a refusal as not sent and never writes the token out', function () {
    $http = inboxHttp(new HttpResponse(401, 'no access for secret-token'));

    $lines = (new AgentInboxDispatcher($http, 'prism@prism', true, 'http://genie.test', 'secret-token'))->dispatch(inboxDrift());

    expect($lines)->toBe(['AgentInbox: not sent, status 401: no access for [token]']);
});

it('sends nothing without drift, a recipient, an address or a token', function (int $changes, string $to, string $url, string $token) {
    $http = inboxHttp(new HttpResponse(200, '{}'));
    $report = $changes === 0 ? new DriftReport([]) : inboxDrift($changes);

    (new AgentInboxDispatcher($http, $to, true, $url, $token))->dispatch($report);

    expect($http->sent)->toBe([]);
})->with([
    'no drift' => [0, 'prism@prism', 'http://genie.test', 't'],
    'no recipient' => [1, '', 'http://genie.test', 't'],
    'no address' => [1, 'prism@prism', '', 't'],
    'no token' => [1, 'prism@prism', 'http://genie.test', ''],
]);
