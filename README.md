# otter-agents para PHP

Corre agentes en el motor de [otter-agents](https://github.com/DPS-Software-SRL/otter-agents). El agente se define en el código de la app y sus tools corren en la app. El motor solo ve sus nombres, schemas y resultados.

Pide PHP 8.3 o más nuevo y la extensión curl. 8.3 es la rama más vieja con soporte de php.net. No tiene dependencias de Composer.

```php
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

$classifier = new Agent(
    name: 'claim-classifier',
    model: 'anthropic/claude-sonnet-5-5',
    instructions: 'Classify the claim...',
    output: Classification::class,
    maxSteps: 20,
);

$answer = $classifier->run(
    key: "claim-{$claim->id}",
    message: $claim->text,
    tools: [
        new Tool('find_customer', 'Finds a customer by CUIT', function (string $cuit) use ($db): array {
            return $db->customer($cuit);
        }),
        new Tool('mark_urgent', 'Marks the claim as urgent', function () use ($db, $claim): string {
            $db->markUrgent($claim->id, Tool::callId());
            return 'marked';
        }),
    ],
);

$answer->category; // Category::Billing
```

El ejemplo completo está en `examples/classify.php`.

## Cómo funciona

- `run` bloquea hasta la respuesta. URL y key salen de `OTTER_AGENTS_URL` y `OTTER_AGENTS_KEY`, que Otter pone en el servicio, o de un `new Client($url, $key)` que se pasa con `client:`.
- `key` identifica el run. Si la app se cae, volver a llamar con la misma key retoma el mismo run en vez de empezar otro. En un job de Laravel, la key sale del modelo que procesa el job, así un reintento de la cola retoma el run. Con la misma key y otro spec, el SDK lanza `SpecChangedException`.
- El schema de entrada de una tool sale de los parámetros de su closure, y el de la salida, de los parámetros del constructor de la clase de `output`. Valen `string`, `int`, `float`, `bool`, enums con valores, otras clases con constructor y `mixed`. Un `array` es una lista, y `#[ListOf(Item::class)]` o `#[ListOf('string')]` dice de qué. Un parámetro con valor por defecto o tipo `?T` es opcional. `#[Desc('...')]` agrega la descripción que ve el modelo. Un tipo que JSON no puede llevar, como una unión o una clase sin constructor, lanza `LogicException` al crear el agente o la tool.
- Sin `output`, `run` devuelve el último texto del modelo.
- Las tools que el modelo pide juntas corren una después de otra, porque PHP no tiene hilos.
- Cualquier `Throwable` dentro de una tool le llega al modelo como error de la tool y no corta el run. Eso incluye un `TypeError` porque el modelo mandó un argumento de otro tipo.
- El motor puede pedir dos veces la misma llamada. Una tool con efectos usa `Tool::callId()` como clave de idempotencia.
- Los errores de red y los `503` se reintentan con backoff y la misma key. Los demás llegan como `InvalidException`, `UnauthorizedException`, `NotFoundException`, `SpecChangedException`, `LimitException`, `RunFailedException` o `RunCancelledException`. Todas extienden `OtterAgentsException`, que trae el código del protocolo en `errorCode` y si se puede reintentar en `retryable`. `LimitException` aparece con el tope de runs simultáneos del tenant y cuando el run llega a su tope de pasos o de duración: un job puede reprogramarse.
- `runtime` elige el loop del agente: `'langgraph'` (el valor por defecto del motor), `'deepagents'` o `'claude'` (Claude Agent SDK). Con `sandbox: true` el agente tiene tools de archivos y de shell en un sandbox de E2B del run, en cualquier runtime.
- Nada cancela el run solo. Un motor caído lanza `UnavailableException` y deja el run vivo, para que un reintento con la misma key lo retome. Para cancelar está `$client->cancel($runId)`, que lanza `RunFinishedException` si el run ya terminó.

En PHP-FPM, un `run` ocupa un worker mientras dura. En un request van solo agentes cortos. Los demás van en un job de la cola.

## Instalarlo en una app

El repo es privado, así que Composer lo baja de GitHub con credenciales:

```json
{
    "repositories": [{"type": "vcs", "url": "https://github.com/DPS-Software-SRL/otter-agents-php"}],
    "require": {"dps-software-srl/otter-agents": "^0.1"}
}
```

Falta decidir cómo lo instala el build de una imagen en Otter, que no tiene credenciales de GitHub. Hay tres opciones: hacer público el repo, usar Packagist privado o pasar `COMPOSER_AUTH` como secreto del build.

## Pruebas

Las pruebas corren en Docker con la imagen de PHP 8.3, así se prueba la versión mínima:

```bash
docker run --rm -u $(id -u):$(id -g) -v "$PWD":/app -w /app -e COMPOSER_HOME=/tmp/composer composer:2 install
docker run --rm -u $(id -u):$(id -g) -v "$PWD":/app -w /app php:8.3-cli php vendor/bin/phpunit
```

`SchemaTest` y `AgentTest` no necesitan nada más. `AgentTest` levanta con `php -S` un motor falso (`tests/fake_engine.php`) que contesta con un guion.

`E2ETest` corre contra un motor de verdad cuyos workers usan el modelo de guion de `engine/tests/e2e_worker.py` en otter-agents, así que no llama a ningún modelo. Desde `engine/` de otter-agents, con el Postgres de `engine/compose.yaml` levantado:

```bash
export DATABASE_URL=postgresql://otter:otter@127.0.0.1:55432/otter_agents PORT=18931 LONG_POLL_S=2 \
  E2E_CALLS_FILE=/tmp/calls.txt E2E_KEYS_FILE=/tmp/keys.txt E2E_SANDBOX_DIR=/tmp/sandboxes E2E_SLOW_S=3 \
  PYTHONPATH=$PWD ANTHROPIC_API_KEY=unused \
  ADMIN_TOKEN=$(uv run python -c "import secrets; print(secrets.token_urlsafe(32))")
mkdir -p /tmp/sandboxes
.venv/bin/python -m otter_engine api & .venv/bin/python tests/e2e_worker.py &
admin() { curl -sf -X "$1" "http://127.0.0.1:18931/admin/v1$2" -H "Authorization: Bearer $ADMIN_TOKEN" "${@:3}"; }
admin PUT /tenants/t1 -H 'Content-Type: application/json' -d '{}'
KEY=$(admin POST /tenants/t1/keys | uv run python -c "import json, sys; print(json.load(sys.stdin)['key'])")
```

Y desde este repo:

```bash
docker run --rm --network host -u $(id -u):$(id -g) -v "$PWD":/app -w /app \
  -e OTTER_AGENTS_E2E_URL=http://127.0.0.1:18931 -e OTTER_AGENTS_E2E_KEY=$KEY php:8.3-cli php vendor/bin/phpunit
```

## Versiones

La versión está en `Client::VERSION` (`src/Client.php`), que va en el `User-Agent` como `otter-agents-php/0.1.0`, y los releases son tags `v0.1.0`. Al subirla hay que subir también `SDK_LATEST` en `engine/otter_engine/runs.py` de otter-agents, con la que `/admin/v1/usage` marca como viejas las versiones anteriores.
