<?php

declare(strict_types=1);

namespace Gemini\Responses;

use Gemini\Exceptions\UnserializableResponse;
use Gemini\Testing\Responses\Concerns\Fakeable;
use Generator;
use IteratorAggregate;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * @template T
 *
 * @implements  IteratorAggregate<int, T>
 */
final class StreamResponse implements IteratorAggregate
{
    use Fakeable;

    /**
     * Creates a new Stream ResponseDTO instance.
     *
     * @param  class-string<T>  $responseClass
     */
    public function __construct(
        private readonly string $responseClass,
        private readonly ResponseInterface $response,
    ) {
        //
    }

    /**
     * @return Generator<int, T>
     *
     * @throws UnserializableResponse
     */
    public function getIterator(): Generator
    {
        while (! $this->response->getBody()->eof()) {
            $line = $this->readLine($this->response->getBody());

            if ($line === '') {
                continue;
            }

            try {
                $response = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new UnserializableResponse($exception);
            }

            yield $this->responseClass::from($response);
        }
    }

    /**
     * Read a line from the stream.
     */
    private function readLine(StreamInterface $stream): string
    {
        $buffer = '';

        while (! $stream->eof()) {
            $buffer .= $stream->read(1);

            if (strlen($buffer) === 1 && $buffer !== '{') {
                $buffer = '';
            }

            if (json_decode($buffer) !== null) {
                return $buffer;
            }
        }

        return rtrim($buffer, ']');
    }
}
