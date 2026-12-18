<?php

declare(strict_types=1);

namespace OtterAgents;

/**
 * JSON Schema from PHP types, and PHP values from JSON. A tool's input is its closure's
 * parameters and an output class's fields are its constructor's parameters, so both follow the
 * same rules:
 *
 * - string, int, float and bool; a backed enum gives "enum" with its values;
 * - a class gives an object with its constructor's parameters as fields;
 * - array is a list, and #[ListOf(Item::class)] or #[ListOf('string')] says of what;
 * - mixed, or no type, takes any JSON value;
 * - a parameter is required unless it has a default value or a nullable type;
 * - #[Desc('...')] gives the description the model sees.
 *
 * Other types (unions, object, callable, a class without a constructor) throw LogicException
 * when the agent or the tool is defined, because they are mistakes in the code, not in the data.
 *
 * Fields keep the order of the parameters, so the same code always sends the same bytes: the
 * spec goes to the engine on every run, and the engine compares it with the run's first spec.
 */
final class Schema
{
    /** The schema of an output class: an object with its constructor's parameters. */
    public static function ofClass(string $class): array
    {
        return self::objectOf($class, []);
    }

    /** The schema of a tool's input: an object with the closure's parameters. */
    public static function ofParameters(\ReflectionFunctionAbstract $fn): array
    {
        return self::object($fn, []);
    }

    /**
     * The named arguments to call $fn with the decoded JSON in $data. Keys that aren't
     * parameters are dropped. A missing required parameter is left out, so the call throws.
     */
    public static function arguments(\ReflectionFunctionAbstract $fn, array $data): array
    {
        $arguments = [];
        foreach ($fn->getParameters() as $parameter) {
            if (array_key_exists($parameter->getName(), $data)) {
                $arguments[$parameter->getName()] = self::value(
                    $parameter->getType(), self::listOf($parameter), $data[$parameter->getName()]);
            }
        }
        return $arguments;
    }

    /** An instance of $class built from the decoded JSON in $data, through its constructor. */
    public static function hydrate(string $class, mixed $data): object
    {
        if (!is_array($data)) {
            throw new \TypeError(sprintf('%s needs a JSON object, not %s', $class, get_debug_type($data)));
        }
        $constructor = (new \ReflectionClass($class))->getConstructor();
        return new $class(...self::arguments($constructor, $data));
    }

    private static function object(\ReflectionFunctionAbstract $fn, array $building): array
    {
        $properties = [];
        $required = [];
        foreach ($fn->getParameters() as $parameter) {
            $where = self::where($fn) . ' $' . $parameter->getName();
            if ($parameter->isVariadic()) {
                throw new \LogicException("$where: a variadic parameter can't be a field");
            }
            $type = $parameter->getType();
            $schema = self::ofType($type, self::listOf($parameter), $building, $where);
            $desc = $parameter->getAttributes(Desc::class)[0] ?? null;
            if ($desc !== null) {
                $schema['description'] = $desc->newInstance()->text;
            }
            $properties[$parameter->getName()] = self::json($schema);
            if (!$parameter->isDefaultValueAvailable() && !($type !== null && $type->allowsNull())) {
                $required[] = $parameter->getName();
            }
        }
        // (object): no parameters is "properties": {}, which json_encode would write as [].
        $schema = ['type' => 'object', 'properties' => (object) $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }
        return $schema;
    }

    private static function objectOf(string $class, array $building): array
    {
        if (!class_exists($class)) {
            throw new \LogicException("$class is not a class");
        }
        if (isset($building[$class])) {
            throw new \LogicException("$class contains itself, and a JSON Schema here can't be recursive");
        }
        $constructor = (new \ReflectionClass($class))->getConstructor();
        if ($constructor === null || !$constructor->isPublic()) {
            throw new \LogicException("$class needs a public constructor whose parameters are its fields");
        }
        return self::object($constructor, $building + [$class => true]);
    }

    private static function ofType(?\ReflectionType $type, ?string $listOf, array $building, string $where): array
    {
        if ($type === null) {
            return [];
        }
        if (!$type instanceof \ReflectionNamedType) {
            throw new \LogicException("$where: the type $type is a union; use one type, or ?Type");
        }
        if ($type->getName() === 'array') {
            return $listOf === null
                ? ['type' => 'array']
                : ['type' => 'array', 'items' => self::json(self::ofName($listOf, $building, $where))];
        }
        return self::ofName($type->getName(), $building, $where);
    }

    private static function ofName(string $name, array $building, string $where): array
    {
        switch ($name) {
            case 'string':
                return ['type' => 'string'];
            case 'int':
                return ['type' => 'integer'];
            case 'float':
                return ['type' => 'number'];
            case 'bool':
            case 'true':
            case 'false':
                return ['type' => 'boolean'];
            case 'mixed':
                return [];
            case 'array':
                return ['type' => 'array'];
        }
        if (enum_exists($name)) {
            $enum = new \ReflectionEnum($name);
            if (!$enum->isBacked()) {
                throw new \LogicException("$where: the enum $name needs string or int values to go in JSON");
            }
            $values = array_map(fn (\ReflectionEnumBackedCase $case) => $case->getBackingValue(), $enum->getCases());
            return ['type' => (string) $enum->getBackingType() === 'int' ? 'integer' : 'string', 'enum' => $values];
        }
        if (class_exists($name)) {
            return self::objectOf($name, $building);
        }
        throw new \LogicException("$where: JSON can't carry the type $name");
    }

    private static function value(?\ReflectionType $type, ?string $listOf, mixed $data): mixed
    {
        if ($data === null || !$type instanceof \ReflectionNamedType) {
            return $data;
        }
        if ($type->getName() === 'array' && $listOf !== null && is_array($data)) {
            return array_map(fn ($item) => self::valueOfName($listOf, $item), $data);
        }
        return self::valueOfName($type->getName(), $data);
    }

    private static function valueOfName(string $name, mixed $data): mixed
    {
        if ($data === null) {
            return null;
        }
        if ($name === 'float' && is_int($data)) {
            return (float) $data; // JSON writes 2.0 as 2
        }
        if (enum_exists($name)) {
            return $name::from($data);
        }
        if (class_exists($name)) {
            return self::hydrate($name, $data);
        }
        return $data; // a wrong scalar fails in the call, with strict types
    }

    private static function listOf(\ReflectionParameter $parameter): ?string
    {
        $attribute = $parameter->getAttributes(ListOf::class)[0] ?? null;
        return $attribute?->newInstance()->type;
    }

    private static function where(\ReflectionFunctionAbstract $fn): string
    {
        return $fn instanceof \ReflectionMethod ? $fn->getDeclaringClass()->getName() : 'tool';
    }

    /** An empty schema (any value) as {} instead of []. */
    private static function json(array $schema): array|\stdClass
    {
        return $schema === [] ? new \stdClass() : $schema;
    }
}
