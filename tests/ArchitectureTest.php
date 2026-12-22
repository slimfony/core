<?php

declare(strict_types=1);

namespace Slimfony\Core\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slimfony\Core\Auth\Principal;
use Slimfony\Core\Config\Env;
use Slimfony\Core\Database\Retry;
use Slimfony\Core\Kernel;

/**
 * The code rules from GUIDELINES.md that a machine can check, so a review never has to.
 * They apply to the library and to the test support code alike.
 */
final class ArchitectureTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}> directory, namespace
     */
    public static function codeBases(): iterable
    {
        yield 'src' => [__DIR__ . '/../src', 'Slimfony\\Core\\'];
        yield 'tests/Support' => [__DIR__ . '/Support', 'Slimfony\\Core\\Tests\\Support\\'];
    }

    /**
     * @return array<string, class-string> file => class name
     */
    private static function classesIn(string $directory, string $namespace): array
    {
        $classes = [];
        $root = (string) realpath($directory);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                $name = $namespace . str_replace('/', '\\', str_replace('\\', '/', substr($file->getPathname(), \strlen($root) + 1, -4)));
                self::assertTrue(class_exists($name) || interface_exists($name) || enum_exists($name), $name . ' does not match its file name (PSR-4)');
                $classes[$file->getPathname()] = $name;
            }
        }
        self::assertNotSame([], $classes);

        return $classes;
    }

    #[DataProvider('codeBases')]
    public function testEveryFileDeclaresStrictTypes(string $directory, string $namespace): void
    {
        foreach (array_keys(self::classesIn($directory, $namespace)) as $file) {
            self::assertMatchesRegularExpression('/^<\?php\s+declare\(strict_types=1\);/', (string) file_get_contents($file), $file);
        }
    }

    #[DataProvider('codeBases')]
    public function testEveryClassIsFinalOrAbstract(string $directory, string $namespace): void
    {
        foreach (self::classesIn($directory, $namespace) as $name) {
            $class = new \ReflectionClass($name);
            if ($class->isInterface() || $class->isEnum()) {
                continue;
            }
            self::assertTrue($class->isFinal() || $class->isAbstract(), $name . ' must be final (or abstract): composition over inheritance');
        }
    }

    #[DataProvider('codeBases')]
    public function testEveryClassConstantHasANativeType(string $directory, string $namespace): void
    {
        foreach (self::classesIn($directory, $namespace) as $name) {
            foreach (new \ReflectionClass($name)->getReflectionConstants() as $constant) {
                if ($constant->getDeclaringClass()->getName() === $name && !$constant->isEnumCase()) { // an enum case is not a constant with a type
                    self::assertTrue($constant->hasType(), \sprintf('%s::%s needs a native type (PHP 8.3 typed constants)', $name, $constant->getName()));
                }
            }
        }
    }

    #[DataProvider('codeBases')]
    public function testEveryMethodThatImplementsOrOverridesIsMarkedWithOverride(string $directory, string $namespace): void
    {
        foreach (self::classesIn($directory, $namespace) as $name) {
            $class = new \ReflectionClass($name);
            foreach ($class->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $name || $method->isConstructor() || $method->isPrivate() || ($class->isEnum() && \in_array($method->getName(), ['cases', 'from', 'tryFrom'], true))) { // the built-in methods of an enum
                    continue;
                }
                $parent = $class->getParentClass();
                $inherited = (false !== $parent && $parent->hasMethod($method->getName()))
                    || [] !== array_filter($class->getInterfaces(), static fn(\ReflectionClass $i): bool => $i->hasMethod($method->getName()));
                if ($inherited) {
                    self::assertNotSame([], $method->getAttributes(\Override::class), \sprintf('%s::%s() needs #[\Override]', $name, $method->getName()));
                }
            }
        }
    }

    public function testEveryLibraryClassStatesWhetherItIsPublicApiOrInternal(): void
    {
        foreach (self::classesIn(__DIR__ . '/../src', 'Slimfony\\Core\\') as $name) {
            $doc = new \ReflectionClass($name)->getDocComment();
            self::assertTrue(false !== $doc && 1 === preg_match('/@(api|internal)\b/', $doc), $name . ' needs @api or @internal (the SemVer promise covers @api only)');
        }
    }

    #[DataProvider('codeBases')]
    public function testAClassWhoseEveryPropertyIsReadonlyIsAReadonlyClass(string $directory, string $namespace): void
    {
        $offenders = [];
        foreach (self::classesIn($directory, $namespace) as $name) {
            $class = new \ReflectionClass($name);
            if ($class->isInterface() || $class->isEnum() || $class->isReadOnly() || false !== $class->getParentClass()) { // a readonly class cannot extend one that is not
                continue;
            }
            $properties = $class->getProperties();
            if ([] !== $properties && array_all($properties, static fn(\ReflectionProperty $property): bool => $property->isReadOnly())) {
                $offenders[] = $name;
            }
        }
        self::assertSame([], $offenders, 'every property of these classes is readonly: declare the class readonly');
    }

    #[DataProvider('codeBases')]
    public function testNoErrorIsSuppressedWithTheAtOperator(string $directory, string $namespace): void
    {
        // creating a socket reports through the socket layer, which the stream error API (error_mode) does not cover
        $allowed = ['ProcessMetricsEndpoint.php' => 1];
        foreach (array_keys(self::classesIn($directory, $namespace)) as $file) {
            $suppressions = \count(array_filter(\PhpToken::tokenize((string) file_get_contents($file)), static fn(\PhpToken $token): bool => $token->is('@')));
            self::assertSame($allowed[basename($file)] ?? 0, $suppressions, $file . ': no @ suppression; use the stream error_mode or check before the call');
        }
    }

    #[DataProvider('codeBases')]
    public function testNoParameterIsImplicitlyNullable(string $directory, string $namespace): void
    {
        foreach (self::classesIn($directory, $namespace) as $name) {
            foreach (new \ReflectionClass($name)->getMethods() as $method) {
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $nullDefault = $parameter->isDefaultValueAvailable() && null === $parameter->getDefaultValue();
                    self::assertFalse($nullDefault && null !== $type && !$type->allowsNull(), \sprintf('%s::%s(): $%s defaults to null, so its type must say ?', $name, $method->getName(), $parameter->getName()));
                }
            }
        }
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function resultsThatMustBeUsed(): iterable
    {
        yield 'the response of a request' => [Kernel::class, 'handle'];
        yield 'what a read returned' => [Retry::class, 'read'];
        yield 'the principal of the request' => [Principal::class, 'from'];
        foreach (['get', 'string', 'int', 'bool'] as $getter) {
            yield 'Env::' . $getter => [Env::class, $getter];
        }
    }

    /**
     * A caller that drops one of these results has a bug (a response never sent, a value read for nothing): PHP warns.
     *
     * @param class-string $class
     */
    #[DataProvider('resultsThatMustBeUsed')]
    public function testResultsThatMustBeUsedAreMarkedNoDiscard(string $class, string $method): void
    {
        self::assertCount(1, new \ReflectionMethod($class, $method)->getAttributes(\NoDiscard::class), $class . '::' . $method . '() needs #[\NoDiscard]');
    }
}
