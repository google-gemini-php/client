<?php

use Gemini\Client;
use Gemini\Data\Content;
use Gemini\Enums\Role;
use Gemini\Exceptions\ErrorException;
use Gemini\Responses\GenerativeModel\GenerateContentResponse;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

beforeEach(function () {
    $this->history = [
        Content::parse('My name is Ada.'),
        Content::parse('Hello Ada.', Role::MODEL),
    ];
});

test('a failed chat request can be retried without repeating its input in history', function (bool $streamed, int $status) {
    $requests = [];
    $client = chatHistoryClient([
        new Response($status, ['Content-Type' => 'application/json'], json_encode([
            'error' => ['code' => $status, 'message' => 'Try again later.', 'status' => 'UNAVAILABLE'],
        ])),
        $streamed
            ? streamedChatResponse([[['text' => 'Hello ']], [['text' => 'again.']]])
            : new Response(200, [], json_encode(GenerateContentResponse::fake()->toArray())),
    ], $requests);
    $chat = $client->generativeModel('models/gemini-2.5-flash')->startChat(history: $this->history);

    expect(fn () => $streamed ? iterator_to_array($chat->streamSendMessage('Remember me?')) : $chat->sendMessage('Remember me?'))
        ->toThrow(ErrorException::class);
    expect($chat->history)->toBe($this->history);

    if ($streamed) {
        iterator_to_array($chat->streamSendMessage('Remember me?'));
    } else {
        $chat->sendMessage('Remember me?');
    }

    $first = json_decode((string) $requests[0]['request']->getBody(), true);
    $retry = json_decode((string) $requests[1]['request']->getBody(), true);
    expect($retry['contents'])->toBe($first['contents'])->toHaveCount(3)
        ->and($chat->history)->toHaveCount(4);
})->with([
    'response 429' => [false, 429],
    'response 503' => [false, 503],
    'stream 429' => [true, 429],
    'stream 503' => [true, 503],
]);

test('a chat stream that fails after a chunk leaves the completed history intact', function () {
    $requests = [];
    $response = streamedChatResponse([[['text' => 'Partial answer.']], [['text' => 'Never received.']]]);
    $body = $response->getBody();
    $data = json_decode((string) $body, true);
    $body->rewind();
    $firstChunkEnd = 1 + strlen(json_encode($data[0]));
    $failure = new RuntimeException('Connection reset while reading the response');
    $broken = FnStream::decorate($body, ['read' => function (int $length) use ($body, $firstChunkEnd, $failure): string {
        if ($body->tell() >= $firstChunkEnd) {
            throw $failure;
        }

        return $body->read($length);
    }]);
    $client = chatHistoryClient([
        $response->withBody($broken),
        streamedChatResponse([[['text' => 'Complete answer.']]]),
    ], $requests);
    $chat = $client->generativeModel('models/gemini-2.5-flash')->startChat(history: $this->history);
    $stream = $chat->streamSendMessage('Remember me?');

    expect($stream->current()->text())->toBe('Partial answer.');
    expect(fn () => iterator_to_array($stream))->toThrow($failure);
    expect($chat->history)->toBe($this->history);

    iterator_to_array($chat->streamSendMessage('Remember me?'));

    $first = json_decode((string) $requests[0]['request']->getBody(), true);
    $retry = json_decode((string) $requests[1]['request']->getBody(), true);
    expect($retry['contents'])->toBe($first['contents'])->toHaveCount(3)
        ->and($chat->history)->toHaveCount(4)
        ->and($chat->history[3]->parts[0]->text)->toBe('Complete answer.');
});

test('an abandoned chat stream does not add an unanswered input to the next request', function () {
    $requests = [];
    $client = chatHistoryClient([
        streamedChatResponse([[['text' => 'Partial answer.']], [['text' => 'Not consumed.']]]),
        new Response(200, [], json_encode(GenerateContentResponse::fake()->toArray())),
    ], $requests);
    $chat = $client->generativeModel('models/gemini-2.5-flash')->startChat(history: $this->history);
    $stream = $chat->streamSendMessage('Abandoned question.');

    expect($stream->current()->text())->toBe('Partial answer.');
    unset($stream);

    expect($chat->history)->toBe($this->history);
    $chat->sendMessage('A different question.');

    $next = json_decode((string) $requests[1]['request']->getBody(), true);
    expect($next['contents'])->toBe([
        $this->history[0]->toArray(),
        $this->history[1]->toArray(),
        Content::parse('A different question.')->toArray(),
    ]);
});

test('finishing a stream preserves exchanges completed while it was pending', function () {
    $requests = [];
    $response = GenerateContentResponse::fake();
    $client = chatHistoryClient([
        streamedChatResponse([[['text' => 'First ']], [['text' => 'answer.']]]),
        new Response(200, [], json_encode($response->toArray())),
    ], $requests);
    $chat = $client->generativeModel('models/gemini-2.5-flash')->startChat(history: $this->history);
    $stream = $chat->streamSendMessage('First question.');
    $stream->current();

    $chat->sendMessage('Second question.');
    iterator_to_array($stream);

    expect(array_map(fn (Content $content): array => $content->toArray(), $chat->history))->toBe([
        $this->history[0]->toArray(),
        $this->history[1]->toArray(),
        Content::parse('Second question.')->toArray(),
        $response->candidates[0]->content->toArray(),
        Content::parse('First question.')->toArray(),
        Content::parse('First answer.', Role::MODEL)->toArray(),
    ]);
});

/** @param ResponseInterface[] $responses */
function chatHistoryClient(array $responses, array &$requests): Client
{
    $handler = HandlerStack::create(new MockHandler($responses));
    $handler->push(Middleware::history($requests));

    return Gemini::factory()->withHttpClient(new HttpClient(['handler' => $handler]))->make();
}
