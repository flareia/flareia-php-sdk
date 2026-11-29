<?php

use FlareIA\Sdk\Api;
use FlareIA\Sdk\Resource;
use FlareIA\Sdk\Scope;
use FlareIA\Sdk\Senders\Sender;
use FlareIA\Sdk\Spans\Span;
use FlareIA\Sdk\Support\TraceEnvelopeBatcher;
use FlareIA\Sdk\Tracer;

require __DIR__.'/../vendor/autoload.php';

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;

    if ($condition) {
        return;
    }

    $failures++;
    fwrite(STDERR, $message.PHP_EOL);
}

$batcher = new TraceEnvelopeBatcher;
$envelope = fn (array $spans): array => ['spans' => $spans];

$small = $batcher->split([
    ['name' => 'a'],
    ['name' => 'b'],
], $envelope, 1024);

check(count($small) === 1, 'spans under the limit stay in one batch');
check($small[0]['spans'] === [['name' => 'a'], ['name' => 'b']], 'a single batch keeps every span');

$spans = [];
for ($i = 0; $i < 20; $i++) {
    $spans[] = ['name' => 'query-'.$i, 'sql' => str_repeat('x', 80)];
}

$batches = $batcher->split($spans, $envelope, 400);
$flat = [];
foreach ($batches as $index => $batch) {
    $encoded = json_encode($batch);
    check(is_string($encoded), 'batch '.$index.' encodes');
    if (count($batch['spans']) > 1) {
        check(strlen((string) $encoded) <= 400, 'batch '.$index.' exceeds 400 bytes');
    }
    foreach ($batch['spans'] as $span) {
        $flat[] = $span;
    }
}

check($flat === $spans, 'split drops or reorders spans');
check(count($batches) > 1, 'spans over the limit were not split');

$huge = ['name' => 'huge', 'sql' => str_repeat('y', 1000)];
$alone = $batcher->split([$huge, ['name' => 'next']], $envelope, 200);
check(count($alone) === 2, 'an oversized span is not merged with the next one');
check($alone[0]['spans'] === [$huge], 'an oversized span is still sent whole');
check($alone[1]['spans'] === [['name' => 'next']], 'the span after an oversized one is kept');

$sender = new class implements Sender
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function post(string $endpoint, string $apiKey, array $payload): void
    {
        $this->sent[] = $payload;
    }
};

$tracer = new Tracer(new Api($sender, 'https://flareia.com.br', 'key'), Resource::make('prod', '1', 'php'), new Scope('flareia-php'));
$traceId = $tracer->currentTraceId();
$spanCount = 2500;

for ($i = 0; $i < $spanCount; $i++) {
    $tracer->record(new Span(
        traceId: $traceId,
        spanId: Tracer::newSpanId(),
        parentSpanId: null,
        name: 'query-'.$i,
        type: 'query',
        startTimeUnixNano: 1,
        endTimeUnixNano: 2,
        attributes: ['db.statement' => str_repeat('select ', 40).$i],
    ));
}

$tracer->flush();

check(count($sender->sent) > 1, 'flush sent the trace in a single envelope');

$names = [];
foreach ($sender->sent as $payload) {
    $encoded = json_encode($payload);
    check(is_string($encoded) && strlen($encoded) <= TraceEnvelopeBatcher::MAX_BYTES, 'flushed envelope exceeds 1 MB');
    foreach ($payload['resourceSpans'][0]['scopeSpans'][0]['spans'] as $span) {
        check($span['traceId'] === $traceId, 'a batched span changed trace id');
        $names[] = $span['name'];
    }
}

$expected = array_map(fn (int $i): string => 'query-'.$i, range(0, $spanCount - 1));
check($names === $expected, 'flush dropped or reordered spans');

$sentBefore = count($sender->sent);
$tracer->flush();
check(count($sender->sent) === $sentBefore, 'a second flush resends the same trace');

if ($failures > 0) {
    fwrite(STDERR, $failures." assertion(s) failed".PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "ok\n");
