<?php

declare(strict_types=1);

namespace Webong\Cogent\Concerns;

use Webong\Cogent\Attributes\Snapshot;
use Illuminate\Container\Container;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;
use ReflectionClass;
use Webong\Cogent\Attributes\WithResource;
use Webong\Cogent\Attributes\WithResponse;
use Webong\Cogent\Resources\ResourcePreparer;

/**
 * A drop-in for Laravel's SerializesModels. Restored models load what their
 * resource renders, and the relations they had are read from the cache when
 * they are cacheable, instead of being queried again one by one.
 *
 * On a #[Snapshot] event using BroadcastsResources, the payload is rendered at
 * dispatch instead and the models are kept whole, so the worker runs no query.
 */
trait SerializesPreparedModels
{
    use SerializesModels {
        __serialize as serializeModels;
        __unserialize as unserializeModels;
        restoreCollection as restoreModelCollection;
    }
    private const COGENT_SNAPSHOT = '__cogent_snapshot';

    /**
     * Serialize models as identifiers, the way SerializesModels does, unless the
     * event is a #[Snapshot]: then its properties are kept whole and the payload
     * is rendered now, so the worker runs no query.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        // Only events that render their payload through BroadcastsResources can snapshot it.
        if (! $this->snapshotsBroadcast() || ! method_exists($this, 'renderBroadcastPayload')) {
            return $this->serializeModels();
        }

        $values = [];

        foreach ((new ReflectionClass(static::class))->getProperties() as $property) {
            if ($property->isStatic() || ! $property->isInitialized($this) || $property->getName() === 'cogentSnapshot') {
                continue;
            }

            $values[$property->getName()] = $property->getValue($this);
        }

        $values[self::COGENT_SNAPSHOT] = $this->renderBroadcastPayload();

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function __unserialize(array $values): void
    {
        if (array_key_exists(self::COGENT_SNAPSHOT, $values)) {
            $this->restoreSnapshot($values);

            return;
        }

        $this->unserializeModels($values);

        $preparer = $this->cogentPreparer();
        $request = Container::getInstance()->make('request');

        foreach ((new ReflectionClass($this))->getProperties() as $property) {
            $resourceAttribute = $property->getAttributes(WithResource::class)[0] ?? null;
            $responseAttribute = $property->getAttributes(WithResponse::class)[0] ?? null;

            if ($resourceAttribute === null && $responseAttribute === null) {
                continue;
            }

            if ($property->isStatic() || ! $property->isInitialized($this)) {
                continue;
            }

            $value = $property->getValue($this);

            if (! ($value instanceof Model || $value instanceof EloquentCollection)) {
                continue;
            }

            $models = $value instanceof Model ? [$value] : $value;
            $resourceClass = null;

            if ($resourceAttribute !== null) {
                $resourceClass = $resourceAttribute->newInstance()->class;
            }

            if ($responseAttribute !== null) {
                $responseConfig = $responseAttribute->newInstance();

                foreach ($models as $model) {
                    if ($responseConfig->appends !== null) {
                        $model->setAppends($responseConfig->appends);
                    }

                    if ($responseConfig->hidden !== null) {
                        $model->setHidden($responseConfig->hidden);
                    }

                    if ($responseConfig->visible !== null) {
                        $model->setVisible($responseConfig->visible);
                    }
                }

                $resourceClass ??= $responseConfig->resource;
            }

            if ($resourceClass !== null) {
                $preparer->prepare($models, $resourceClass, $request, [], []);
            }
        }
    }

    /**
     * @param  ModelIdentifier  $value
     * @return Model
     */
    public function restoreModel($value)
    {
        $model = $this->getQueryForModelRestoration(
            (new ($value->getClass()))->setConnection($value->connection),
            $value->id,
        )->useWritePdo()->firstOrFail();

        $this->cogentPreparer()->restore([$model], $value->relations, Container::getInstance()->make('request'));

        return $model;
    }

    /**
     * @param  ModelIdentifier  $value
     * @return EloquentCollection<int, Model>
     */
    protected function restoreCollection($value)
    {
        $collection = $this->restoreModelCollection($value);

        $this->cogentPreparer()->restore($collection, $value->relations, Container::getInstance()->make('request'));

        return $collection;
    }

    private function snapshotsBroadcast(): bool
    {
        return (new ReflectionClass(static::class))->getAttributes(Snapshot::class) !== []
            || in_array(SnapshotsBroadcasts::class, class_uses_recursive(static::class), true);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function restoreSnapshot(array $values): void
    {
        $class = new ReflectionClass($this);

        foreach ($values as $name => $value) {
            if ($name === self::COGENT_SNAPSHOT) {
                $class->getProperty('cogentSnapshot')->setValue($this, $value);

                continue;
            }

            if ($class->hasProperty($name) && ! $class->getProperty($name)->isStatic()) {
                $class->getProperty($name)->setValue($this, $value);
            }
        }
    }

    private function cogentPreparer(): ResourcePreparer
    {
        return Container::getInstance()->make(ResourcePreparer::class);
    }
}
