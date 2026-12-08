<?php

declare(strict_types=1);

namespace Webong\Cogent\Http\Migrate;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mutable fields shared by request, response, and data migrations.
 */
final class Payload
{
    private bool $changed = false;

    /**
     * @param  array<mixed>  $fields
     */
    private function __construct(
        private array $fields,
        private readonly ?Request $request = null,
        private readonly ?Response $response = null,
        private readonly bool $hasFields = true,
    ) {
    }

    public static function forRequest(Request $request): self
    {
        $fields = match (true) {
            $request->isJson() => $request->json()->all(),
            in_array($request->getRealMethod(), ['GET', 'HEAD'], true) => $request->query->all(),
            default => $request->request->all(),
        };

        return new self($fields, request: $request);
    }

    public static function forResponse(Response $response): self
    {
        if ($response instanceof JsonResponse) {
            $fields = $response->getData(true);

            return new self(is_array($fields) ? $fields : [], response: $response, hasFields: is_array($fields));
        }

        $contentType = mb_strtolower($response->headers->get('Content-Type', ''));
        $content = $response->getContent();

        if (str_contains($contentType, 'json') && is_string($content)) {
            $fields = json_decode($content, true);

            if (json_last_error() === JSON_ERROR_NONE && is_array($fields)) {
                return new self($fields, response: $response);
            }
        }

        return new self([], response: $response, hasFields: false);
    }

    /**
     * @param  array<mixed>  $fields
     */
    public static function forData(array $fields): self
    {
        return new self($fields);
    }

    public function request(): ?Request
    {
        return $this->request;
    }

    public function response(): ?Response
    {
        return $this->response;
    }

    /**
     * @return array<mixed>
     */
    public function data(): array
    {
        return $this->fields;
    }

    public function rename(string $from, string $to): self
    {
        if ($this->hasFields && $from !== $to && array_key_exists($from, $this->fields)) {
            $this->fields[$to] = $this->fields[$from];
            unset($this->fields[$from]);
            $this->changed = true;
        }

        return $this;
    }

    /**
     * @param  list<string>  $into
     * @param  Closure(mixed): array<mixed>  $using
     */
    public function split(string $field, array $into, Closure $using): self
    {
        if (! $this->hasFields || ! array_key_exists($field, $this->fields)) {
            return $this;
        }

        $values = $using($this->fields[$field]);

        if (! array_is_list($values) || count($values) !== count($into)) {
            throw new InvalidArgumentException('A split migration must return one value for each target field.');
        }

        unset($this->fields[$field]);

        foreach ($into as $index => $name) {
            $this->fields[$name] = $values[$index];
        }

        $this->changed = true;

        return $this;
    }

    /**
     * @param  list<string>  $fields
     * @param  Closure(mixed...): mixed  $using
     */
    public function combine(array $fields, string $into, Closure $using): self
    {
        if (! $this->hasFields) {
            return $this;
        }

        foreach ($fields as $field) {
            if (! array_key_exists($field, $this->fields)) {
                return $this;
            }
        }

        $values = array_map(fn (string $field): mixed => $this->fields[$field], $fields);
        $result = $using(...$values);

        foreach ($fields as $field) {
            unset($this->fields[$field]);
        }

        $this->fields[$into] = $result;
        $this->changed = true;

        return $this;
    }

    /**
     * @param  Closure(array<mixed>): array<mixed>  $using
     */
    public function map(Closure $using): self
    {
        if ($this->hasFields) {
            $this->fields = $using($this->fields);
            $this->changed = true;
        }

        return $this;
    }

    public function apply(): void
    {
        if (! $this->changed) {
            return;
        }

        if ($this->request !== null) {
            $this->request->replace($this->fields);
        }

        if ($this->response instanceof JsonResponse) {
            $this->response->setData($this->fields);
            $this->response->headers->remove('Content-Length');
        } elseif ($this->response !== null && $this->hasFields) {
            $this->response->setContent(json_encode($this->fields, JSON_THROW_ON_ERROR));
            $this->response->headers->remove('Content-Length');
        }

        $this->changed = false;
    }
}
