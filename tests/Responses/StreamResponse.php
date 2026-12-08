<?php

use Gemini\Enums\Method;
use Gemini\Exceptions\UnserializableResponse;
use Gemini\Responses\GenerativeModel\GenerateContentResponse;
use Gemini\Responses\StreamResponse;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

test('a malformed streamed JSON object raises an unserializable response', function (string $body) {
    $stream = new StreamResponse(GenerateContentResponse::class, new Response(body: $body));

    expect(fn () => iterator_to_array($stream))->toThrow(UnserializableResponse::class);
})->with([
    'unfinished array' => '[{"candidates":[',
    'unfinished text' => '[{"candidates":[{"content":{"parts":[{"text":"unfinished',
    'invalid value' => '[{"candidates":invalid}]',
]);

test('a truncated later chunk does not complete a model stream successfully', function () {
    $first = (string) streamedChatResponse([[['text' => 'Partial reply.']]])->getBody();
    $body = substr($first, 0, -1).',{"candidates":[';
    $model = 'models/gemini-2.5-flash';
    $client = mockStreamClient(Method::POST, "$model:streamGenerateContent", new Response(body: $body));
    $stream = $client->generativeModel($model)->streamGenerateContent('Tell a story.')->getIterator();

    expect($stream->current()->text())->toBe('Partial reply.');
    expect(fn () => $stream->next())->toThrow(UnserializableResponse::class);
});

test('a valid JSON stream ignores its array trailer and whitespace', function (string $suffix) {
    $text = 'A brace }, a quote " and a slash \\.';
    $response = streamedChatResponse([[['text' => $text]], [['text' => ' Done.']]]);
    $stream = new StreamResponse(GenerateContentResponse::class, $response->withBody(
        Utils::streamFor((string) $response->getBody().$suffix)
    ));

    expect(array_map(fn (GenerateContentResponse $chunk): string => $chunk->text(), iterator_to_array($stream)))
        ->toBe([$text, ' Done.']);
})->with(['no suffix' => '', 'newline' => "\n", 'whitespace' => "\r\n \t"]);

test('an empty streamed response array has no chunks', function () {
    $stream = new StreamResponse(GenerateContentResponse::class, new Response(body: "[ \r\n ]\n"));

    expect(iterator_to_array($stream))->toBe([]);
});
