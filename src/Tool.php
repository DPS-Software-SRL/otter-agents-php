<?php

declare(strict_types=1);

namespace OtterAgents;

/**
 * A function of the app that the model can call. The closure's parameters give the input schema,
 * with the rules of Schema, and what it returns goes to the model as JSON. An exception, or any
 * error, goes back to the model as the tool's error and does not stop the run.
 *
 *     new Tool('find_customer', 'Finds a customer by CUIT', function (string $cuit) use ($db): array {
 *         return $db->customer($cuit);
 *     });
 *
 * The tool can run twice for the same call. A tool with side effects uses Tool::callId() as its
 * idempotency key.
 */
final class Tool
{
    /** The call being run. PHP runs one tool at a time, so a static is enough. */
    private static string $current = '';

    public readonly array $inputSchema;
    private readonly \ReflectionFunction $reflection;

    public function __construct(
        public readonly string $name,
        public readonly string $description,
        private readonly \Closure $fn,
    ) {
        $this->reflection = new \ReflectionFunction($fn);
        $this->inputSchema = Schema::ofParameters($this->reflection);
    }

    /** The id of the tool call being run, or '' outside a tool. */
    public static function callId(): string
    {
        return self::$current;
    }

    public function spec(): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'input_schema' => $this->inputSchema];
    }

    /** Runs the tool for one call. Returns ['output' => ...] or ['error' => '...']. */
    public function call(string $callId, array $input): array
    {
        self::$current = $callId;
        try {
            $output = ($this->fn)(...Schema::arguments($this->reflection, $input));
            json_encode($output, Client::JSON); // fails here, as the tool's error, and not in the next request
            return ['output' => $output];
        } catch (\Throwable $e) {
            return ['error' => (new \ReflectionClass($e))->getShortName() . ': ' . $e->getMessage()];
        } finally {
            self::$current = '';
        }
    }
}
