<?php

declare(strict_types=1);

namespace OtterAgents\Tests;

use OtterAgents\Agent;
use OtterAgents\Client;
use OtterAgents\File;
use OtterAgents\LimitException;
use OtterAgents\RunCancelledException;
use OtterAgents\SpecChangedException;
use OtterAgents\Tool;
use PHPUnit\Framework\TestCase;

/**
 * Against a real engine whose workers run the scripted model of engine/tests/e2e_worker.py in
 * otter-agents: the first word of the message picks what the model does. Skipped unless
 * OTTER_AGENTS_E2E_URL and OTTER_AGENTS_E2E_KEY are set; tests/e2e.sh starts one.
 */
final class E2ETest extends TestCase
{
    private function client(): Client
    {
        $url = getenv('OTTER_AGENTS_E2E_URL') ?: '';
        $key = getenv('OTTER_AGENTS_E2E_KEY') ?: '';
        if ($url === '' || $key === '') {
            $this->markTestSkipped('set OTTER_AGENTS_E2E_URL and OTTER_AGENTS_E2E_KEY to run against an engine');
        }
        return new Client($url, $key);
    }

    private static function unique(string $word): string
    {
        return $word . ' ' . hrtime(true);
    }

    private static function scripted(?string $output = null, ?int $maxSteps = null): Agent
    {
        return new Agent('e2e-php', 'anthropic/scripted', 'Answer with what the tools return.', output: $output, maxSteps: $maxSteps);
    }

    /** lookup, counting its calls in $calls. Record b doesn't exist. */
    private static function lookup(array &$calls): Tool
    {
        return new Tool('lookup', 'Looks up a record', function (string $id) use (&$calls): array {
            $calls[] = Tool::callId();
            if ($id === 'b') {
                throw new \RuntimeException('record b not found');
            }
            return ['id' => $id, 'name' => 'ACME'];
        });
    }

    public function testToolsOfABatchAndToolErrors(): void
    {
        $client = $this->client();
        $calls = [];
        $text = self::scripted()->run(key: self::unique('k'), message: self::unique('lookup'), tools: [self::lookup($calls)], client: $client);

        $answer = json_decode($text, true);
        $this->assertSame(['call_0_a', 'call_0_b'], $calls);
        $this->assertSame('success', $answer['call_0_a']['status']);
        $this->assertSame(['id' => 'a', 'name' => 'ACME'], json_decode($answer['call_0_a']['content'], true));
        $this->assertSame('error', $answer['call_0_b']['status']);
        $this->assertStringContainsString('record b not found', $answer['call_0_b']['content']);
    }

    public function testFilesReachTheModel(): void
    {
        $client = $this->client();
        $message = self::unique('files');
        $csv = new File('plans.csv', 'text/csv', "cuit,plan\n30-1,premium\n");
        $text = self::scripted()->run(key: self::unique('k'), message: $message, client: $client, files: [$csv]);

        // The scripted model answers with the blocks of the first message.
        $this->assertSame(['Attached file: plans.csv', "text-plain:text/plain:cuit,plan\n30-1,premium\n", $message],
            json_decode($text, true));
    }

    public function testStructuredOutput(): void
    {
        $client = $this->client();
        $out = self::scripted(Label::class)->run(key: self::unique('k'), message: self::unique('structured'), client: $client);
        $this->assertEquals(new Label('urgent', 7), $out);
    }

    public function testTheSameKeyPicksUpTheSameRun(): void
    {
        $client = $this->client();
        $key = self::unique('k');
        $message = self::unique('lookup');
        $calls = [];
        $first = self::scripted()->run(key: $key, message: $message, tools: [self::lookup($calls)], client: $client);
        $second = self::scripted()->run(key: $key, message: $message, tools: [self::lookup($calls)], client: $client);
        $this->assertSame($first, $second);
        $this->assertCount(2, $calls, 'the second run was already completed: no tool ran again');
    }

    public function testALongPollCutIsAskedAgain(): void
    {
        // slow: one lookup, then a model turn of E2E_SLOW_S seconds, longer than the engine's LONG_POLL_S.
        $client = $this->client();
        $calls = [];
        $text = self::scripted()->run(key: self::unique('k'), message: self::unique('slow'), tools: [self::lookup($calls)], client: $client);
        $this->assertSame('success', json_decode($text, true)['call_0_0']['status']);
    }

    public function testTheStepLimit(): void
    {
        $client = $this->client();
        $calls = [];
        try {
            self::scripted(maxSteps: 3)->run(key: self::unique('k'), message: self::unique('loop'), tools: [self::lookup($calls)], client: $client);
            $this->fail('no LimitException');
        } catch (LimitException $e) {
            $this->assertSame('max_steps', $e->errorCode);
        }
    }

    public function testCancelAndSpecChanged(): void
    {
        $client = $this->client();
        $key = self::unique('k');
        $message = self::unique('slow');
        $calls = [];
        $tools = [self::lookup($calls)];
        $agent = self::scripted();
        $run = $client->createRun(['key' => $key, 'agent' => $agent->name, 'spec' => $agent->spec($tools), 'input' => ['message' => $message]]);
        $client->cancel($run['id']);

        // The same key picks up the same run, which is cancelled.
        try {
            $agent->run(key: $key, message: $message, tools: $tools, client: $client);
            $this->fail('no RunCancelledException');
        } catch (RunCancelledException) {
        }

        $other = new Agent('e2e-php', 'anthropic/scripted', 'Something else.');
        $this->expectException(SpecChangedException::class);
        $other->run(key: $key, message: $message, client: $client);
    }
}
