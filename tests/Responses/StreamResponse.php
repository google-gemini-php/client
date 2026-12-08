<?php

use Gemini\Enums\Method;
use Gemini\Exceptions\UnserializableResponse;
use Gemini\Responses\GenerativeModel\GenerateContentResponse;
use Gemini\Responses\StreamResponse;
use GuzzleHttp\Psr7\FnStream;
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

test('stream framing keeps braces, quotes and backslashes inside strings', function (int $slashes) {
    $text = 'Привет '.str_repeat('\\', $slashes).'" } { text'.str_repeat('\\', $slashes);
    $response = streamedChatResponse([[['text' => $text]], [['text' => 'Next.']]]);
    $stream = new StreamResponse(GenerateContentResponse::class, $response);

    expect(array_map(fn (GenerateContentResponse $chunk): string => $chunk->text(), iterator_to_array($stream)))
        ->toBe([$text, 'Next.']);
})->with([0, 1, 2, 3, 4]);

test('stream framing keeps nested tool arguments in their object', function () {
    $arguments = ['filters' => ['items' => [['pattern' => '{"value":"}"}'], ['path' => '\\server\\share']]], 'ids' => [1, 2]];
    $response = streamedChatResponse([
        [['functionCall' => ['name' => 'lookup', 'args' => $arguments]]],
        [['text' => 'Next.']],
    ]);
    $chunks = iterator_to_array(new StreamResponse(GenerateContentResponse::class, $response));

    expect($chunks)->toHaveCount(2)
        ->and($chunks[0]->parts()[0]->functionCall->args)->toBe($arguments)
        ->and($chunks[1]->text())->toBe('Next.');
});

test('a large inline image chunk is preserved before the next response', function () {
    $data = base64_encode(str_repeat('x', 65536));
    $response = streamedChatResponse([
        [['inlineData' => ['mimeType' => 'image/png', 'data' => $data]]],
        [['text' => 'Next.']],
    ]);
    $chunks = iterator_to_array(new StreamResponse(GenerateContentResponse::class, $response));

    expect($chunks)->toHaveCount(2)
        ->and($chunks[0]->parts()[0]->inlineData->data)->toBe($data)
        ->and($chunks[1]->text())->toBe('Next.');
});

test('the first JSON object is delivered before more stream data is available', function () {
    $prefix = substr((string) streamedChatResponse([[['text' => 'First.']]])->getBody(), 0, -1);
    $next = substr((string) streamedChatResponse([[['text' => 'Next.']]])->getBody(), 1);
    $source = Utils::streamFor($prefix.','.$next);
    $released = false;
    $body = FnStream::decorate($source, ['read' => function (int $length) use ($source, $prefix, &$released): string {
        if (! $released) {
            $remaining = strlen($prefix) - $source->tell();
            if ($remaining <= 0) {
                throw new RuntimeException('The next chunk is waiting for the first to be delivered.');
            }
            $length = min($length, $remaining);
        }

        return $source->read($length);
    }]);
    $stream = (new StreamResponse(GenerateContentResponse::class, new Response(body: $body)))->getIterator();

    expect($stream->current()->text())->toBe('First.');
    $released = true;
    $stream->next();
    expect($stream->current()->text())->toBe('Next.');
    $stream->next();
    expect($stream->valid())->toBeFalse();
});

test('an empty read between an escape and quote does not end the string', function () {
    $text = 'Quote " and } are still text.';
    $response = streamedChatResponse([[['text' => $text]], [['text' => 'Next.']]]);
    $source = $response->getBody();
    $pauseAt = strpos((string) $source, '\\"') + 1;
    $source->rewind();
    $paused = false;
    $body = FnStream::decorate($source, ['read' => function (int $length) use ($source, $pauseAt, &$paused): string {
        if (! $paused && $source->tell() === $pauseAt) {
            $paused = true;

            return '';
        }

        return $source->read($length);
    }]);
    $chunks = iterator_to_array(new StreamResponse(GenerateContentResponse::class, $response->withBody($body)));

    expect($paused)->toBeTrue()
        ->and($chunks)->toHaveCount(2)
        ->and($chunks[0]->text())->toBe($text)
        ->and($chunks[1]->text())->toBe('Next.');
});
