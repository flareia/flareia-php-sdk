<?php

namespace FlareIA\Sdk\Support;

/**
 * Splits one trace into sequential envelopes that stay under the Lambda
 * invoke limit. Spans keep their original order and contents.
 */
class TraceEnvelopeBatcher
{
    public const MAX_BYTES = 1_048_576;

    /**
     * @param  list<array<string, mixed>>  $spans
     * @param  callable(list<array<string, mixed>>): array<string, mixed>  $envelope
     * @return list<array<string, mixed>>
     */
    public function split(array $spans, callable $envelope, int $maxBytes = self::MAX_BYTES): array
    {
        if ($spans === []) {
            return [];
        }

        $encoded = [];

        foreach ($spans as $span) {
            $json = json_encode($span);

            if (! is_string($json)) {
                return [$envelope($spans)];
            }

            $encoded[] = $json;
        }

        $overhead = $this->overhead($envelope, $spans[0], $encoded[0]);

        if ($overhead === null) {
            return [$envelope($spans)];
        }

        $batches = [];
        $count = count($spans);
        $start = 0;

        while ($start < $count) {
            $end = $start;
            $size = $overhead + strlen($encoded[$start]);

            while ($end + 1 < $count) {
                $next = $size + 1 + strlen($encoded[$end + 1]);

                if ($next > $maxBytes) {
                    break;
                }

                $size = $next;
                $end++;
            }

            $batches[] = $envelope(array_slice($spans, $start, $end - $start + 1));
            $start = $end + 1;
        }

        return $batches;
    }

    /**
     * Bytes of the envelope around a single span, including the JSON array brackets.
     * Extra spans then cost their encoded length plus one comma.
     */
    private function overhead(callable $envelope, array $sampleSpan, string $sampleJson): ?int
    {
        $encoded = json_encode($envelope([$sampleSpan]));

        if (! is_string($encoded)) {
            return null;
        }

        $overhead = strlen($encoded) - strlen($sampleJson);

        if ($overhead < 2) {
            return null;
        }

        return $overhead;
    }
}
