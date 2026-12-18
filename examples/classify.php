<?php

// Classifies a claim with two tools of the app and a typed answer. Needs OTTER_AGENTS_URL and
// OTTER_AGENTS_KEY. php examples/classify.php [runtime]

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use OtterAgents\Agent;
use OtterAgents\Desc;
use OtterAgents\Tool;

enum Category: string
{
    case Billing = 'billing';
    case Service = 'service';
    case Other = 'other';
}

final class Classification
{
    public function __construct(
        public Category $category,
        public bool $urgent,
        #[Desc('one sentence for the support team')] public string $summary,
    ) {
    }
}

$customers = ['30-71234567-8' => ['name' => 'ACME SA', 'debt' => 0, 'plan' => 'premium']];
$urgent = [];

$classifier = new Agent(
    name: 'classify-php',
    model: 'anthropic/claude-haiku-5-5',
    instructions: 'Classify the customer claim. If it mentions a CUIT, look up the customer first. '
        . 'Premium customers with billing problems are urgent: mark them with mark_urgent.',
    output: Classification::class,
    maxSteps: 10,
    runtime: $argv[1] ?? null,
);

$answer = $classifier->run(
    key: 'classify-php-' . time(),
    message: 'I am writing for CUIT 30-71234567-8. The March invoice never arrived and this month '
        . 'you charged my card twice. I need it fixed this week.',
    tools: [
        new Tool('find_customer', 'Finds a customer by CUIT. Returns name, debt and plan.',
            function (#[Desc('CUIT with dashes')] string $cuit) use ($customers): array {
                return $customers[$cuit] ?? throw new OutOfBoundsException("no customer with CUIT $cuit");
            }),
        // It can run twice for the same call: the call id is its idempotency key.
        new Tool('mark_urgent', 'Marks the claim as urgent.', function () use (&$urgent): string {
            $urgent[Tool::callId()] = true;
            return 'marked';
        }),
    ],
    userId: 'examples',
    tags: ['example' => 'classify-php'],
);

printf("%s, urgent: %s, marked %d time(s)\n%s\n",
    $answer->category->value, $answer->urgent ? 'yes' : 'no', count($urgent), $answer->summary);
