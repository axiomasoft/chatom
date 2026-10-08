<?php

declare(strict_types=1);
use Roave\BackwardCompatibility\DetectChanges\BCBreak\FunctionBased\ExcludeInternalFunction;
use Roave\BackwardCompatibility\DetectChanges\BCBreak\FunctionBased\ParameterNameChanged;
use Roave\BetterReflection\BetterReflection;
use Roave\BetterReflection\Reflector\DefaultReflector;
use Roave\BetterReflection\SourceLocator\Type\Composer\Factory\MakeLocatorForComposerJson;

require __DIR__.'/vendor/autoload.php';

function owningReflector(string $directory): DefaultReflector
{
    $reflection = new BetterReflection;

    return new DefaultReflector((new MakeLocatorForComposerJson)($directory, $reflection->astLocator()));
}

if ($argv[1] === '--compare-final') {
    // Roave 8.23's final-class branch omits ParameterNameChanged. Reuse its native comparator here.
    $oldClasses = [];
    $newClasses = [];
    foreach (owningReflector($argv[2])->reflectAllClasses() as $class) {
        $oldClasses[$class->getName()] = $class;
    }
    foreach (owningReflector($argv[3])->reflectAllClasses() as $class) {
        $newClasses[$class->getName()] = $class;
    }
    $errors = [];
    $check = new ExcludeInternalFunction(new ParameterNameChanged);
    foreach ($oldClasses as $name => $oldClass) {
        if (! $oldClass->isFinal() || ! isset($newClasses[$name]) || preg_match('/\s+@internal\s+/', $oldClass->getDocComment() ?? '')) {
            continue;
        }
        $newMethods = [];
        foreach ($newClasses[$name]->getImmediateMethods() as $method) {
            $newMethods[strtolower($method->getName())] = $method;
        }
        foreach ($oldClass->getImmediateMethods() as $method) {
            $newMethod = $newMethods[strtolower($method->getName())] ?? null;

            if (! $method->isPublic() || $newMethod === null) {
                continue;
            }
            foreach ($check($method, $newMethod) as $change) {
                $errors[] = ['description' => $change->description, 'path' => null, 'line' => null, 'column' => null, 'modificationType' => $change->getModificationType()];
            }
        }
    }
    echo json_encode(['errors' => $errors], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
    exit(0);
}

$reflector = owningReflector($argv[1]);
$classes = array_values(array_unique(array_map(static fn ($class): string => $class->getName(), $reflector->reflectAllClasses())));
$functions = array_values(array_unique(array_map(static fn ($function): string => $function->getName(), $reflector->reflectAllFunctions())));
sort($classes);
sort($functions);
echo json_encode(['classes' => $classes, 'functions' => $functions], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
