<?php

declare(strict_types=1);

namespace OtterAgents\Tests;

use OtterAgents\Agent;
use OtterAgents\Client;
use OtterAgents\Desc;
use OtterAgents\ListOf;
use OtterAgents\Schema;
use OtterAgents\Tool;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    public function testOutputClass(): void
    {
        $this->assertSame(
            '{"type":"object","properties":{'
            . '"category":{"type":"string","enum":["billing","service","other"],"description":"billing, service or other"},'
            . '"urgent":{"type":"boolean"},'
            . '"lines":{"type":"array","items":{"type":"object","properties":{"product":{"type":"string"},"amount":{"type":"number"}},"required":["product","amount"]}},'
            . '"note":{"type":"string"}},'
            . '"required":["category","urgent"]}',
            json_encode(Schema::ofClass(Classification::class), Client::JSON),
        );
    }

    public function testToolWithoutParametersHasAnEmptyObject(): void
    {
        $tool = new Tool('ping', 'Pings', fn () => 'pong');
        $this->assertSame(
            '{"name":"ping","description":"Pings","input_schema":{"type":"object","properties":{}}}',
            json_encode($tool->spec(), Client::JSON),
        );
    }

    public function testToolParameters(): void
    {
        $tool = new Tool('find', 'Finds', function (
            #[Desc('CUIT with dashes')] string $cuit,
            int $limit = 10,
            #[ListOf('string')] array $fields = [],
            mixed $extra = null,
            ?Category $category = null,
        ) {
            return null;
        });
        $this->assertSame(
            '{"type":"object","properties":{'
            . '"cuit":{"type":"string","description":"CUIT with dashes"},'
            . '"limit":{"type":"integer"},'
            . '"fields":{"type":"array","items":{"type":"string"}},'
            . '"extra":{},'
            . '"category":{"type":"string","enum":["billing","service","other"]}},'
            . '"required":["cuit"]}',
            json_encode($tool->inputSchema, Client::JSON),
        );
    }

    public function testSpecLeavesOutWhatIsNotSet(): void
    {
        $agent = new Agent('a', 'anthropic/claude-haiku-5-5', 'Do it.');
        $this->assertSame(
            '{"model":"anthropic/claude-haiku-5-5","instructions":"Do it.","tools":[]}',
            json_encode($agent->spec([]), Client::JSON),
        );
        $agent = new Agent('a', 'm', 'i', output: Label::class, maxSteps: 5, maxDurationS: 60, runtime: 'claude', sandbox: true);
        $spec = $agent->spec(['x' => new Tool('ping', 'Pings', fn () => 'pong')]);
        $this->assertSame(['max_steps' => 5, 'max_duration_s' => 60], $spec['limits']);
        $this->assertSame('claude', $spec['runtime']);
        $this->assertTrue($spec['sandbox']);
        $this->assertSame([0], array_keys($spec['tools']), 'tools is a list even with string keys');
    }

    public function testHydrate(): void
    {
        $out = Schema::hydrate(Classification::class, [
            'category' => 'billing', 'urgent' => true, 'lines' => [['product' => 'a', 'amount' => 3]], 'unknown' => 1,
        ]);
        $this->assertEquals(new Classification(Category::Billing, true, [new Line('a', 3.0)]), $out);
        $this->assertSame(3.0, $out->lines[0]->amount);
    }

    public function testHydrateRejectsWrongValues(): void
    {
        $this->expectException(\ValueError::class);
        Schema::hydrate(Classification::class, ['category' => 'nope', 'urgent' => true]);
    }

    public function testUnionsAreRejected(): void
    {
        $this->expectException(\LogicException::class);
        new Tool('t', 't', fn (int|string $id) => $id);
    }

    public function testRecursiveClassesAreRejected(): void
    {
        $this->expectException(\LogicException::class);
        Schema::ofClass(Node::class);
    }

    public function testClassesWithoutConstructorAreRejected(): void
    {
        $this->expectException(\LogicException::class);
        new Agent('a', 'm', 'i', output: NoConstructor::class);
    }

    public function testToolErrorsGoToTheModel(): void
    {
        $tool = new Tool('t', 't', function (int $id): string {
            throw new \DomainException("no record $id");
        });
        $this->assertSame(['error' => 'DomainException: no record 7'], $tool->call('c1', ['id' => 7]));
        $this->assertStringStartsWith('TypeError: ', $tool->call('c1', ['id' => 'seven'])['error']);
        $this->assertStringStartsWith('ArgumentCountError: ', $tool->call('c1', [])['error']);
    }

    public function testCallId(): void
    {
        $tool = new Tool('t', 't', fn () => Tool::callId());
        $this->assertSame(['output' => 'c9'], $tool->call('c9', []));
        $this->assertSame('', Tool::callId());
    }
}
