# otter-agents para PHP

SDK de PHP para correr agentes en el motor de [otter-agents](https://github.com/DPS-Software-SRL/otter-agents). El agente y sus tools se definen en la app. El motor corre el modelo, y cuando el modelo pide una tool, el SDK la ejecuta en la app y le manda el resultado al motor.

Necesita PHP 8.3 o más nuevo y la extensión curl. No usa otros paquetes.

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

`run` espera a que el agente termine y devuelve un `Classification`. El ejemplo completo, que se puede correr, está en `examples/classify.php`.

## Conexión con el motor

El SDK toma la URL del motor y la key del tenant de `OTTER_AGENTS_URL` y `OTTER_AGENTS_KEY`. En Otter esas variables ya están en el servicio. Fuera de Otter se pasan a mano con `client: new Client($url, $key)`.

## La key del run

La app elige la key de cada run, como `claim-{$claim->id}` en el ejemplo. Si la app se cae en medio de un run, llamar a `run` de nuevo con la misma key retoma ese run en vez de empezar otro. Por eso conviene correr los agentes en un job de la cola, con una key armada con el id de lo que procesa el job: si la cola reintenta el job, retoma el run.

Si se usa la misma key con un agente distinto (otro modelo, otras instrucciones u otras tools), el SDK lanza `SpecChangedException`.

## Tipos

El modelo ve un schema JSON de cada tool, y el SDK lo arma con los parámetros de la closure. Con la respuesta pasa lo mismo: el schema sale de los parámetros del constructor de la clase de `output`, y `run` devuelve un objeto de esa clase. Sin `output`, `run` devuelve el texto final del modelo.

| En PHP | En el schema |
|---|---|
| `string`, `int`, `float`, `bool` | el mismo tipo |
| un enum con valores, como `Category` | uno de sus valores |
| una clase con constructor | un objeto con los parámetros del constructor |
| `array` con `#[ListOf(Line::class)]` o `#[ListOf('string')]` | una lista de ese tipo |
| `mixed` o sin tipo | cualquier valor |

Un parámetro con valor por defecto o con tipo `?T` es opcional. `#[Desc('...')]` le agrega una descripción para el modelo. Las uniones como `int|string` y las clases sin constructor no tienen schema, y el SDK lanza `LogicException` al crear el agente o la tool.

## Errores en las tools

Si una tool lanza una excepción, el modelo la recibe como resultado de la tool y el run sigue. Lo mismo pasa con el `TypeError` de PHP cuando el modelo manda un argumento de otro tipo.

Si la app se cae después de correr una tool y antes de mandar el resultado, al retomar el run la tool corre otra vez. Una tool que escribe algo puede usar `Tool::callId()` para no hacerlo dos veces, como `mark_urgent` en el ejemplo.

## Errores del motor

El SDK reintenta solo los errores de red y las respuestas 503. Los demás errores llegan como excepciones, todas subclases de `OtterAgentsException`:

| Excepción | Cuándo |
|---|---|
| `InvalidException` | el motor rechazó el pedido, o faltan la URL o la key |
| `UnauthorizedException` | la key del tenant no vale |
| `NotFoundException` | el run no existe |
| `SpecChangedException` | la key del run ya se usó con otro agente |
| `LimitException` | el tenant tiene demasiados runs a la vez, o el run llegó a su tope de pasos (`maxSteps`) o de duración (`maxDurationS`) |
| `RunFailedException` | el run falló en el motor |
| `RunCancelledException` | alguien canceló el run |
| `RunFinishedException` | se quiso cancelar un run que ya había terminado |
| `UnavailableException` | el motor no contestó ni después de 8 reintentos |

Con `UnavailableException` el run sigue vivo en el motor, y llamar a `run` con la misma key lo retoma. Para cancelarlo está `$client->cancel($runId)`.

## Runtime y sandbox

`runtime` elige qué corre el loop del agente en el motor: `'langgraph'` (el que usa el motor si no se pasa), `'deepagents'` o `'claude'` (Claude Agent SDK). Con `sandbox: true` el agente tiene además un sandbox de E2B con archivos y shell, en cualquiera de los tres.

## Archivos

`files` le manda archivos al modelo junto con el mensaje: PDF, imágenes (png, jpeg, gif, webp) y texto (txt, csv, md, html, json, xml), hasta 20 y 5 MB en total.

```php
$answer = $agent->run(key: 'claim-8812', message: $text, files: [File::read('/tmp/factura.pdf')]);
```

`File::read` saca el tipo de la extensión; si no la conoce, se pasa `mediaType`, o se arma `new File($name, $mediaType, $bytes)`. Un tipo que el modelo no lee es `InvalidException`, así que Word y Excel se convierten antes a PDF o a texto. Si el motor es anterior a los archivos, el SDK cancela el run y lanza `InvalidException` con `errorCode` `files_unsupported`, porque el modelo contestaría sin verlos.

## Dónde correrlo

`run` bloquea el proceso mientras el agente trabaja. En PHP-FPM eso ocupa un worker, así que en un request web van solo agentes que terminan en pocos segundos, y los demás en un job de la cola. Si el modelo pide varias tools a la vez, el SDK las corre una por una.

## Instalación

El repo es privado, así que Composer lo baja de GitHub con las credenciales de quien instala:

```json
{
    "repositories": [{"type": "vcs", "url": "https://github.com/DPS-Software-SRL/otter-agents-php"}],
    "require": {"dps-software-srl/otter-agents": "^0.1"}
}
```

Todavía no está resuelto cómo lo instala el build de una imagen en Otter, que no tiene esas credenciales.

## Pruebas

Las pruebas corren en Docker, con la imagen de PHP 8.3 para probar la versión mínima. No hace falta tener PHP instalado.

```bash
docker run --rm -u $(id -u):$(id -g) -v "$PWD":/app -w /app -e COMPOSER_HOME=/tmp/composer composer:2 install
docker run --rm -u $(id -u):$(id -g) -v "$PWD":/app -w /app php:8.3-cli php vendor/bin/phpunit
```

Así corren todas menos `E2ETest`, que necesita un motor de verdad y se saltea. Para correrla:

```bash
tests/e2e.sh ../otter-agents
```

El script levanta el motor de otter-agents con un modelo de prueba que sigue un guion fijo, así que no gasta tokens, y al final lo apaga. Necesita el venv del motor (`engine/.venv`) y su Postgres de pruebas (`docker compose up -d --wait` en `engine/`).

## Versiones

La versión del SDK está en `Client::VERSION` y el SDK la manda en cada pedido. Para sacar una nueva hay que subir ese número, crear el tag `vX.Y.Z` y actualizar la versión de PHP en `SDK_LATEST` (`engine/otter_engine/runs.py` de otter-agents). Con esa tabla el motor detecta qué apps usan un SDK viejo.
