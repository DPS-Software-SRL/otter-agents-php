<?php

declare(strict_types=1);

namespace OtterAgents;

/**
 * An agent defined once and run many times. It doesn't talk to the engine until run().
 *
 * $output is a class whose constructor's parameters are the fields of the answer (see Schema);
 * without it the run returns the model's last text. $runtime is 'langgraph' (the engine's
 * default), 'deepagents' or 'claude'. $sandbox gives the run an E2B sandbox with file and shell
 * tools, in any runtime.
 *
 * @template T of object
 */
final class Agent
{
    public readonly ?array $outputSchema;

    /** @param class-string<T>|null $output */
    public function __construct(
        public readonly string $name,
        public readonly string $model,
        public readonly string $instructions,
        public readonly ?string $output = null,
        public readonly ?int $maxSteps = null,
        public readonly ?int $maxDurationS = null,
        public readonly ?string $runtime = null,
        public readonly bool $sandbox = false,
    ) {
        $this->outputSchema = $output === null ? null : Schema::ofClass($output);
    }

    /**
     * Runs the agent until it answers and returns the answer: an instance of the output class,
     * or the model's last text.
     *
     * $key identifies the run: calling again with the same key (after a crash, or from a job's
     * retry) picks up the same run instead of starting another. The tools of a batch run one
     * after the other, in this process.
     *
     * $files go to the model with the message (File::read($path)). The engine takes up to 20,
     * 5 MB in all, and rejects types the model can't read with InvalidException.
     *
     * Nothing here cancels the run: an engine that keeps failing throws UnavailableException
     * and leaves the run alive, so a retry with the same key picks it up. Client::cancel() stops
     * a run on purpose.
     *
     * @param Tool[]                $tools
     * @param array<string, string> $tags
     * @param File[]                $files
     * @return T|string|null
     */
    public function run(
        string $key,
        string $message,
        array $tools = [],
        ?Client $client = null,
        ?string $threadId = null,
        ?string $userId = null,
        array $tags = [],
        array $files = [],
    ): mixed {
        $client ??= new Client();
        $input = ['message' => $message];
        if ($files !== []) {
            $input['files'] = array_values(array_map(fn (File $file) => $file->body(), $files));
        }
        $body = ['key' => $key, 'agent' => $this->name, 'spec' => $this->spec($tools), 'input' => $input];
        if ($threadId !== null && $threadId !== '') {
            $body['thread_id'] = $threadId;
        }
        if ($userId !== null && $userId !== '') {
            $body['user_id'] = $userId;
        }
        if ($tags !== []) {
            $body['tags'] = $tags;
        }
        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name] = $tool;
        }
        $run = $client->createRun($body);
        if ($files !== [] && !array_key_exists('files', $run)) {
            // An engine from before files ignores them, and the model would answer without them.
            try {
                $client->cancel($run['id']);
            } catch (OtterAgentsException) {
            }
            throw new InvalidException('this engine does not read files: it needs a newer otter-agents', 'files_unsupported');
        }
        return $this->follow($client, $run, $byName);
    }

    /** The spec as the engine gets it. Only what is set goes in, so the spec's hash stays the same without it. */
    public function spec(array $tools): array
    {
        $spec = [
            'model' => $this->model,
            'instructions' => $this->instructions,
            'tools' => array_values(array_map(fn (Tool $tool) => $tool->spec(), $tools)),
        ];
        if ($this->outputSchema !== null) {
            $spec['output_schema'] = $this->outputSchema;
        }
        $limits = array_filter(['max_steps' => $this->maxSteps, 'max_duration_s' => $this->maxDurationS]);
        if ($limits !== []) {
            $spec['limits'] = $limits;
        }
        if ($this->runtime !== null && $this->runtime !== '') {
            $spec['runtime'] = $this->runtime;
        }
        if ($this->sandbox) {
            $spec['sandbox'] = true;
        }
        return $spec;
    }

    /** @param array<string, Tool> $tools */
    private function follow(Client $client, array $run, array $tools): mixed
    {
        $results = []; // by call_id, so a pause delivered twice doesn't run a tool again
        while (true) {
            $toSend = [];
            switch ($run['status']) {
                case 'completed':
                    return $this->decode($run);
                case 'failed':
                    $reason = $run['error']['reason'] ?? 'error';
                    $message = $run['error']['message'] ?? '';
                    if ($reason === 'max_steps' || $reason === 'max_duration') {
                        throw new LimitException("$reason: $message", $reason);
                    }
                    throw new RunFailedException("$reason: $message", $reason);
                case 'cancelled':
                    throw new RunCancelledException("run {$run['id']} was cancelled", $run['error']['reason'] ?? 'cancelled');
                case 'requires_action':
                case 'paused': // paused: requires_action with no client for a while
                    $calls = $run['tool_calls'] ?? [];
                    foreach ($calls as $call) {
                        $results[$call['call_id']] ??= self::runTool($call, $tools);
                    }
                    foreach ($calls as $call) {
                        $toSend[] = ['call_id' => $call['call_id']] + $results[$call['call_id']];
                    }
                    break;
                case 'running':
                    break;
                default: // a status this SDK doesn't know yet: keep asking, slowly
                    sleep(1);
            }
            $run = $client->next($run['id'], $run['step'], $toSend);
        }
    }

    private static function runTool(array $call, array $tools): array
    {
        $tool = $tools[$call['name']] ?? null;
        if ($tool === null) {
            return ['error' => "this run has no tool named '{$call['name']}'"];
        }
        return $tool->call($call['call_id'], is_array($call['input'] ?? null) ? $call['input'] : []);
    }

    private function decode(array $run): mixed
    {
        $output = $run['output'] ?? null;
        if ($this->output === null || $output === null) {
            return $output;
        }
        try {
            return Schema::hydrate($this->output, $output);
        } catch (\Throwable $e) {
            throw new OtterAgentsException(
                "the output of run {$run['id']} doesn't fit {$this->output}: {$e->getMessage()}", 'invalid_output', false, $e);
        }
    }
}
