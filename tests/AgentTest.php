<?php

declare(strict_types=1);

namespace OtterAgents\Tests;

use OtterAgents\Agent;
use OtterAgents\Client;
use OtterAgents\File;
use OtterAgents\InvalidException;
use OtterAgents\LimitException;
use OtterAgents\RunCancelledException;
use OtterAgents\RunFailedException;
use OtterAgents\SpecChangedException;
use OtterAgents\Tool;
use OtterAgents\UnavailableException;
use PHPUnit\Framework\TestCase;

/** The run loop against a fake engine (fake_engine.php) that answers from a script. */
final class AgentTest extends TestCase
{
    private static string $dir;
    private static int $port;
    /** @var resource */
    private static $server;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/otter-agents-fake-' . getmypid();
        @mkdir(self::$dir);
        self::$port = 20000 + getmypid() % 20000;
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fake_engine.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes, null, ['FAKE_DIR' => self::$dir],
        );
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', self::$port); $i++) {
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
    }

    /** @param list<array{int, mixed}> $answers status and body of each answer, in order */
    private function engine(array $answers): Client
    {
        file_put_contents(self::$dir . '/script.json', json_encode(
            array_map(fn ($a) => ['status' => $a[0], 'body' => $a[1]], $answers)));
        @unlink(self::$dir . '/count');
        @unlink(self::$dir . '/requests.jsonl');
        return new Client('http://127.0.0.1:' . self::$port, 'oak_test', maxRetries: 3, backoff: 0.01);
    }

    /** @return list<array{method: string, path: string, authorization: string, user_agent: string, body: string}> */
    private function requests(): array
    {
        $lines = file(self::$dir . '/requests.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
        return array_map(fn ($line) => json_decode($line, true), $lines);
    }

    private static function state(string $status, int $step, array $more = []): array
    {
        return ['id' => 'run_1', 'status' => $status, 'step' => $step] + $more;
    }

    public function testToolsRunAndTheirResultsGoInTheNextRequest(): void
    {
        $client = $this->engine([
            [201, self::state('requires_action', 1, ['tool_calls' => [
                ['call_id' => 'c1', 'name' => 'lookup', 'input' => ['id' => 'a']],
                ['call_id' => 'c2', 'name' => 'lookup', 'input' => ['id' => 'b']],
                ['call_id' => 'c3', 'name' => 'missing', 'input' => []],
            ]])],
            [200, self::state('completed', 2, ['output' => 'done', 'usage' => []])],
        ]);
        $lookup = new Tool('lookup', 'Looks up a record', function (string $id): array {
            if ($id === 'b') {
                throw new \RuntimeException('record b not found');
            }
            return ['id' => $id, 'call' => Tool::callId()];
        });
        $agent = new Agent('a', 'anthropic/claude-haiku-5-5', 'Answer.');

        $answer = $agent->run(key: 'k1', message: 'hola', tools: [$lookup], client: $client, userId: 'u1', tags: ['origin' => 'test']);

        $this->assertSame('done', $answer);
        [$create, $next] = $this->requests();
        $this->assertSame(['POST', '/v1/runs'], [$create['method'], $create['path']]);
        $this->assertSame('Bearer oak_test', $create['authorization']);
        $this->assertSame('otter-agents-php/' . Client::VERSION, $create['user_agent']);
        $this->assertSame(
            '{"key":"k1","agent":"a","spec":{"model":"anthropic/claude-haiku-5-5","instructions":"Answer.","tools":['
            . '{"name":"lookup","description":"Looks up a record","input_schema":{"type":"object","properties":{"id":{"type":"string"}},"required":["id"]}}]},'
            . '"input":{"message":"hola"},"user_id":"u1","tags":{"origin":"test"}}',
            $create['body'],
        );
        $this->assertSame('/v1/runs/run_1/next', $next['path']);
        $this->assertSame(
            '{"after_step":1,"tool_results":['
            . '{"call_id":"c1","output":{"id":"a","call":"c1"}},'
            . '{"call_id":"c2","error":"RuntimeException: record b not found"},'
            . '{"call_id":"c3","error":"this run has no tool named \'missing\'"}]}',
            $next['body'],
        );
    }

    public function testAPauseDeliveredTwiceRunsTheToolOnce(): void
    {
        $pause = self::state('requires_action', 1, ['tool_calls' => [['call_id' => 'c1', 'name' => 'count', 'input' => []]]]);
        $client = $this->engine([[201, $pause], [200, $pause], [200, self::state('paused', 1, $pause)], [200, self::state('completed', 2, ['output' => 'ok'])]]);
        $calls = 0;
        $count = new Tool('count', 'Counts', function () use (&$calls): int {
            return ++$calls;
        });

        (new Agent('a', 'm', 'i'))->run(key: 'k', message: 'm', tools: [$count], client: $client);

        $this->assertSame(1, $calls);
        $bodies = array_column(array_slice($this->requests(), 1), 'body');
        $this->assertSame(array_fill(0, 3, '{"after_step":1,"tool_results":[{"call_id":"c1","output":1}]}'), $bodies);
    }

    public function testRunningAndUnknownStatusesAskAgain(): void
    {
        $client = $this->engine([
            [201, self::state('running', 0)],
            [200, self::state('thinking_hard', 1)],
            [200, self::state('completed', 2, ['output' => ['label' => 'urgent', 'score' => 7], 'new_field' => true])],
        ]);
        $answer = (new Agent('a', 'm', 'i', output: Label::class))->run(key: 'k', message: 'm', client: $client);
        $this->assertEquals(new Label('urgent', 7), $answer);
        $this->assertSame('{"after_step":0,"tool_results":[]}', $this->requests()[1]['body']);
    }

    public function test503IsRetriedWithTheSameRequest(): void
    {
        $client = $this->engine([
            [503, ['error' => ['code' => 'unavailable', 'message' => 'busy', 'retryable' => true]]],
            [503, 'not json'],
            [201, self::state('completed', 1, ['output' => 'ok'])],
        ]);
        $this->assertSame('ok', (new Agent('a', 'm', 'i'))->run(key: 'k', message: 'm', client: $client));
        $bodies = array_column($this->requests(), 'body');
        $this->assertCount(3, $bodies);
        $this->assertCount(1, array_unique($bodies));
    }

    public function testTheEngineDownGivesUnavailable(): void
    {
        $client = $this->engine(array_fill(0, 4, [503, ['error' => ['code' => 'unavailable', 'message' => 'busy']]]));
        try {
            (new Agent('a', 'm', 'i'))->run(key: 'k', message: 'm', client: $client);
            $this->fail('no exception');
        } catch (UnavailableException $e) {
            $this->assertTrue($e->retryable);
            $this->assertStringContainsString('after 4 tries', $e->getMessage());
        }
    }

    public function testNetworkErrorsAreRetried(): void
    {
        $client = new Client('http://127.0.0.1:1', 'oak_test', maxRetries: 1, backoff: 0.01);
        $this->expectException(UnavailableException::class);
        $client->getRun('run_1');
    }

    public function testErrorsOfTheProtocolAreTyped(): void
    {
        $client = $this->engine([[409, ['error' => ['code' => 'spec_changed', 'message' => 'other spec', 'retryable' => false]]]]);
        try {
            (new Agent('a', 'm', 'i'))->run(key: 'k', message: 'm', client: $client);
            $this->fail('no exception');
        } catch (SpecChangedException $e) {
            $this->assertSame('spec_changed', $e->errorCode);
            $this->assertSame('other spec', $e->getMessage());
        }
        $this->assertCount(1, $this->requests(), '409 is not retried');
    }

    public function testRunsThatEndBadly(): void
    {
        $cases = [
            [self::state('failed', 3, ['error' => ['reason' => 'max_steps', 'message' => 'too many']]), LimitException::class, 'max_steps'],
            [self::state('failed', 3, ['error' => ['reason' => 'invalid_output', 'message' => 'bad']]), RunFailedException::class, 'invalid_output'],
            [self::state('cancelled', 3), RunCancelledException::class, 'cancelled'],
        ];
        foreach ($cases as [$run, $class, $code]) {
            $client = $this->engine([[201, $run]]);
            try {
                (new Agent('a', 'm', 'i'))->run(key: 'k', message: 'm', client: $client);
                $this->fail("no $class");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertSame($code, $e->errorCode);
            }
        }
    }

    public function testAnOutputThatDoesntFit(): void
    {
        $client = $this->engine([[201, self::state('completed', 1, ['output' => ['label' => 'x']])]]);
        $this->expectExceptionMessageMatches('/doesn\'t fit/');
        (new Agent('a', 'm', 'i', output: Label::class))->run(key: 'k', message: 'm', client: $client);
    }

    public function testTheFilesGoInBase64(): void
    {
        $client = $this->engine([[201, self::state('completed', 1, ['output' => 'ok',
            'files' => [['name' => 'receipt.pdf', 'media_type' => 'application/pdf', 'bytes' => 8]]])]]);
        $pdf = new File('receipt.pdf', 'application/pdf', '%PDF-1.4');

        (new Agent('a', 'm', 'i'))->run(key: 'k', message: 'hi', client: $client, files: [$pdf]);

        $input = json_decode($this->requests()[0]['body'], true)['input'];
        $this->assertSame(['message' => 'hi', 'files' => [
            ['name' => 'receipt.pdf', 'media_type' => 'application/pdf', 'data' => 'JVBERi0xLjQ=']]], $input);
    }

    public function testARunWithoutFilesSendsOnlyTheMessage(): void
    {
        $client = $this->engine([[201, self::state('completed', 1, ['output' => 'ok'])]]);
        (new Agent('a', 'm', 'i'))->run(key: 'k', message: 'hi', client: $client);
        $this->assertSame(['message' => 'hi'], json_decode($this->requests()[0]['body'], true)['input']);
    }

    public function testAnEngineThatIgnoresTheFilesStopsTheRun(): void
    {
        // No "files" in the answer: an engine from before them.
        $client = $this->engine([[201, self::state('running', 0)], [200, self::state('cancelled', 0)]]);
        $pdf = new File('receipt.pdf', 'application/pdf', '%PDF-1.4');
        try {
            (new Agent('a', 'm', 'i'))->run(key: 'k', message: 'hi', client: $client, files: [$pdf]);
            $this->fail('no InvalidException');
        } catch (InvalidException $e) {
            $this->assertSame('files_unsupported', $e->errorCode);
        }
        $this->assertSame(['/v1/runs', '/v1/runs/run_1/cancel'], array_column($this->requests(), 'path'));
    }

    public function testReadTakesTheTypeFromTheExtension(): void
    {
        foreach (['plans.csv' => 'text/csv', 'PHOTO.JPG' => 'image/jpeg', 'receipt.pdf' => 'application/pdf'] as $name => $type) {
            $path = self::$dir . '/' . $name;
            file_put_contents($path, 'x');
            $this->assertEquals(new File($name, $type, 'x'), File::read($path));
        }
        file_put_contents(self::$dir . '/data.zzz', 'x');
        $this->expectException(InvalidException::class);
        File::read(self::$dir . '/data.zzz');
    }

    public function testUrlAndKeyAreRequired(): void
    {
        $this->expectException(InvalidException::class);
        new Client('', '');
    }
}
