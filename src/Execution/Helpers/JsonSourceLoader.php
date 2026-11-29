<?php

	namespace Quellabs\ObjectQuel\Execution\Helpers;

	use Flow\JSONPath\JSONPath;
	use Flow\JSONPath\JSONPathException;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeJsonSource;

	/**
	 * Loads the rows of a JSON source, keyed by `<alias>.<field>`.
	 */
	class JsonSourceLoader {

		/**
		 * Loads a JSON source file, applies its JSONPath expression and prefixes each field with the range alias.
		 * @param AstRangeJsonSource $source
		 * @return list<array<string, mixed>>
		 * @throws QuelException
		 */
		public function load(AstRangeJsonSource $source): array {
			// Load the JSON file, suppressing the PHP warning — the false return value
			// is the signal we act on; the OS error message is captured below instead.
			$contents = @file_get_contents($source->getPath());

			if ($contents === false) {
				throw new QuelException("JSON file not found: {$source->getPath()}");
			}

			// Decode the JSON file
			$decoded = json_decode($contents, true);

			if (json_last_error() !== JSON_ERROR_NONE) {
				throw new QuelException("Error decoding JSON file {$source->getName()}: " . json_last_error_msg());
			}

			// If a JSONPath was given, use it to filter the output.
			// JSONPath::find()->getData() always returns an array of matches.
			// For a path like $.rows, this is [<the rows array>] — one match wrapping
			// the actual row list. We want the matched value itself, not the wrapper.
			if (!empty($source->getExpression())) {
				try {
					$matches = (new JSONPath($decoded))->find($source->getExpression())->getData();
				} catch (JSONPathException $e) {
					throw new QuelException($e->getMessage(), 'jsonpath_error', $e->getCode(), $e);
				}

				// If no matches found, return an empty array
				if (!is_array($matches) || empty($matches)) {
					return [];
				}

				// Unwrap: take the first match, which should be the target array.
				$decoded = $matches[0];
			}

			// Without a JSONPath expression the decoded value is whatever the top-level
			// JSON structure is. If it is not a sequential array of rows there is nothing
			// to iterate — return empty rather than letting foreach blow up on a string
			// or associative object.
			if (!is_array($decoded) || !array_is_list($decoded)) {
				if ($source->getExpression() !== null) {
					$message = "JSONPath expression '{$source->getExpression()}' did not resolve to an array of rows.";
				} else {
					$message = "JSON source '{$source->getPath()}' did not resolve to an array of rows. Use a JSONPath expression (e.g. '$.rows') to select the correct array.";
				}

				throw new QuelException($message);
			}

			// Prefix all items with the range alias
			$result = [];
			$alias = $source->getName();

			foreach ($decoded as $row) {
				$line = [];

				foreach ($row as $key => $value) {
					$line["{$alias}.{$key}"] = $value;
				}

				$result[] = $line;
			}

			return $result;
		}
	}
