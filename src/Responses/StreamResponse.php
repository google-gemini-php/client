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
     * Read a JSON object without decoding each incomplete prefix.
     */
    private function readLine(StreamInterface $stream): string
    {
        $buffer = '';
        $depth = 0;
        $inString = false;
        $escaped = false;

        while (! $stream->eof()) {
            $character = $stream->read(1);

            if ($character === '' || ($buffer === '' && $character !== '{')) {
                continue;
            }

            $buffer .= $character;

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($character === '"') {
                $inString = true;
            } elseif ($character === '{') {
                $depth++;
            } elseif ($character === '}' && --$depth === 0) {
                return $buffer;
            }
        }

        return rtrim($buffer, ']');
    }
}
