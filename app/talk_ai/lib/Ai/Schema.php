<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

/** Enough of JSON Schema to tell a model what is wrong with its arguments or answer. */
final class Schema {
	/** How deep the check follows a schema (nesting, $ref, anyOf). */
	private const DEPTH = 64;
	/** How many values and subschemas one check visits at most (anyOf within anyOf grows fast). */
	private const WORK = 100000;

	private static int $work = 0;

	/**
	 * '' when the value fits, else where and why it does not. The basic check knows type, enum,
	 * required, properties and items (tools' arguments); $full adds what a client's answer
	 * schema (the OpenAI-compatible API) also uses: const, anyOf (one fits) and oneOf (exactly
	 * one fits), additionalProperties false, the bounds of numbers, strings and lists, and $ref
	 * within the schema (#/$defs/…, #/definitions/…), within a budget of depth and work. Not
	 * pattern and format.
	 */
	public static function check(mixed $value, array $schema, string $at = '$', bool $full = false, ?array $root = null, int $depth = 0): string {
		if ($root === null) {
			self::$work = 0;
		}
		$root ??= $schema;
		if (++self::$work > self::WORK) {
			return $at . ': the schema takes too long to check';
		}
		// A client's schema may refer to itself ($ref, anyOf) without end: deeper than any answer needs is refused.
		if ($depth > self::DEPTH) {
			return $at . ': the schema nests deeper than ' . self::DEPTH . ' levels';
		}
		if ($full && is_string($schema['$ref'] ?? null)) {
			$target = self::resolve($root, $schema['$ref']);
			if ($target === null) {
				return $at . ': the schema\'s $ref ' . $schema['$ref'] . ' is not in it';
			}
			// One level of indirection per step: a $ref to itself would never end.
			return $target === $schema ? '' : self::check($value, $target, $at, true, $root, $depth + 1);
		}
		$types = (array)($schema['type'] ?? []);
		if ($types !== [] && !array_filter($types, fn ($t) => self::is($value, (string)$t))) {
			return $at . ' should be ' . implode(' or ', $types);
		}
		if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
			return $at . ' should be one of ' . json_encode($schema['enum'], JSON_UNESCAPED_UNICODE);
		}
		if ($full && ($fail = self::more($value, $schema, $at, $root, $depth)) !== '') {
			return $fail;
		}
		if (!is_array($value)) {
			return '';
		}
		// An empty array is both an object and a list: it is checked as either.
		if (!array_is_list($value) || $value === []) {
			foreach ((array)($schema['required'] ?? []) as $key) {
				if (!array_key_exists($key, $value)) {
					return $at . '.' . $key . ' is missing';
				}
			}
			foreach ((array)($schema['properties'] ?? []) as $key => $sub) {
				if (array_key_exists($key, $value) && is_array($sub) && ($fail = self::check($value[$key], $sub, $at . '.' . $key, $full, $root, $depth + 1)) !== '') {
					return $fail;
				}
			}
			if ($full && ($schema['additionalProperties'] ?? true) === false && !array_is_list($value)) {
				$extra = array_diff(array_map('strval', array_keys($value)), array_map('strval', array_keys((array)($schema['properties'] ?? []))));
				if ($extra !== []) {
					return $at . '.' . reset($extra) . ' is not allowed';
				}
			}
		}
		if (array_is_list($value) && is_array($schema['items'] ?? null)) {
			foreach ($value as $i => $item) {
				if (($fail = self::check($item, $schema['items'], $at . '[' . $i . ']', $full, $root, $depth + 1)) !== '') {
					return $fail;
				}
			}
		}
		return '';
	}

	/** The keywords of the full check besides the basic ones. */
	private static function more(mixed $value, array $schema, string $at, array $root, int $depth): string {
		if (array_key_exists('const', $schema) && $value !== $schema['const']) {
			return $at . ' should be ' . json_encode($schema['const'], JSON_UNESCAPED_UNICODE);
		}
		foreach (['anyOf', 'oneOf'] as $keyword) {
			if (is_array($schema[$keyword] ?? null) && $schema[$keyword] !== []) {
				$fails = array_values(array_map(fn ($sub) => is_array($sub) ? self::check($value, $sub, $at, true, $root, $depth + 1) : '', $schema[$keyword]));
				$fitting = count(array_filter($fails, fn (string $f) => $f === ''));
				if ($fitting === 0) {
					return $at . ' fits none of the allowed forms (' . $fails[0] . ')';
				}
				if ($keyword === 'oneOf' && $fitting > 1) {
					return $at . ' fits more than one of the forms of oneOf';
				}
			}
		}
		if (is_int($value) || is_float($value)) {
			if (is_numeric($schema['minimum'] ?? null) && $value < $schema['minimum']) {
				return $at . ' should be at least ' . (string)$schema['minimum'];
			}
			if (is_numeric($schema['maximum'] ?? null) && $value > $schema['maximum']) {
				return $at . ' should be at most ' . (string)$schema['maximum'];
			}
			if (is_numeric($schema['exclusiveMinimum'] ?? null) && $value <= $schema['exclusiveMinimum']) {
				return $at . ' should be more than ' . (string)$schema['exclusiveMinimum'];
			}
			if (is_numeric($schema['exclusiveMaximum'] ?? null) && $value >= $schema['exclusiveMaximum']) {
				return $at . ' should be less than ' . (string)$schema['exclusiveMaximum'];
			}
		}
		if (is_string($value)) {
			if (is_int($schema['minLength'] ?? null) && mb_strlen($value) < $schema['minLength']) {
				return $at . ' should have at least ' . $schema['minLength'] . ' characters';
			}
			if (is_int($schema['maxLength'] ?? null) && mb_strlen($value) > $schema['maxLength']) {
				return $at . ' should have at most ' . $schema['maxLength'] . ' characters';
			}
		}
		if (is_array($value) && array_is_list($value)) {
			if (is_int($schema['minItems'] ?? null) && count($value) < $schema['minItems']) {
				return $at . ' should have at least ' . $schema['minItems'] . ' items';
			}
			if (is_int($schema['maxItems'] ?? null) && count($value) > $schema['maxItems']) {
				return $at . ' should have at most ' . $schema['maxItems'] . ' items';
			}
		}
		return '';
	}

	/** A $ref within the schema (a JSON pointer from its root), or null. */
	private static function resolve(array $root, string $ref): ?array {
		if (!str_starts_with($ref, '#')) {
			return null;
		}
		$node = $root;
		foreach (array_filter(explode('/', substr($ref, 1)), 'strlen') as $part) {
			$part = str_replace(['~1', '~0'], ['/', '~'], $part);
			if (!is_array($node) || !array_key_exists($part, $node)) {
				return null;
			}
			$node = $node[$part];
		}
		return is_array($node) ? $node : null;
	}

	/** An object schema as providers want it: "properties" an object even when empty. */
	public static function object(array $schema): array {
		$schema['type'] ??= 'object';
		if ($schema['type'] === 'object') {
			$schema['properties'] = (object)($schema['properties'] ?? []);
		}
		return $schema;
	}

	private static function is(mixed $value, string $type): bool {
		return match ($type) {
			'object' => is_array($value) && (!array_is_list($value) || $value === []),
			'array' => is_array($value) && array_is_list($value),
			'string' => is_string($value),
			'number' => is_int($value) || is_float($value),
			'integer' => is_int($value),
			'boolean' => is_bool($value),
			'null' => $value === null,
			default => true,
		};
	}
}
