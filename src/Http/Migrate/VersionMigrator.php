<?php

declare(strict_types=1);

namespace Webong\Cogent\Http\Migrate;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class VersionMigrator
{
    /**
     * @param  array<string, list<class-string<Migration>>>  $versions  Older versions in oldest-to-newest order.
     */
    public function __construct(
        public readonly string $currentVersion,
        private readonly array $versions,
        private readonly Container $container,
    ) {
        if ($currentVersion === '' || array_key_exists($currentVersion, $versions)) {
            throw new InvalidArgumentException('Configure a distinct, non-empty current API version.');
        }
    }

    public function up(Request $request, string $fromVersion): void
    {
        $payload = Payload::forRequest($request);

        foreach (array_reverse($this->migrationsFor($fromVersion)) as $migration) {
            $migration->up($payload);
            $payload->apply();
        }
    }

    /**
     * Apply version steps to an HTTP response or a payload sent outside HTTP.
     *
     * @param  Response|array<mixed>  $value
     */
    public function down(Response|array &$value, string $toVersion): void
    {
        $payload = $value instanceof Response
            ? Payload::forResponse($value)
            : Payload::forData($value);

        foreach ($this->migrationsFor($toVersion) as $migration) {
            $migration->down($payload);
            $payload->apply();
        }

        if (is_array($value)) {
            $value = $payload->data();
        }
    }

    /**
     * @return list<Migration>
     */
    private function migrationsFor(string $version): array
    {
        if ($version === $this->currentVersion) {
            return [];
        }

        $versions = array_map(strval(...), array_keys($this->versions));
        $position = array_search($version, $versions, true);

        if ($position === false) {
            throw new UnsupportedVersionException("Unsupported API version: {$version}");
        }

        $steps = array_slice(array_values($this->versions), $position);
        $migrations = [];

        foreach (array_reverse($steps) as $classes) {
            foreach ($classes as $class) {
                $migration = $this->container->make($class);

                if (! $migration instanceof Migration) {
                    throw new InvalidArgumentException("API migration {$class} must extend ".Migration::class.'.');
                }

                $migrations[] = $migration;
            }
        }

        return $migrations;
    }
}
