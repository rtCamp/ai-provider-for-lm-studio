<?php
/**
 * LM Studio Chat Completions Model.
 *
 * @package rtCamp\AIProviderForLMStudio
 *
 * @since 1.2.5
 */

declare( strict_types=1 );

namespace rtCamp\AIProviderForLMStudio\Models;

use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleTextGenerationModel;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use rtCamp\AIProviderForLMStudio\Provider\LMStudioProvider;
use rtCamp\AIProviderForLMStudio\Settings\LMStudioSettings;

/**
 * Text generation through LM Studio's OpenAI-compatible /v1/chat/completions endpoint.
 *
 * Used for function calling, which LM Studio's native /api/v1/chat endpoint does not support.
 *
 * @since 1.2.5
 */
class LMStudioChatCompletionsModel extends AbstractOpenAiCompatibleTextGenerationModel {

	/**
	 * JSON schema keywords whose value is a map of schemas.
	 *
	 * @since 1.2.5
	 *
	 * @var string[]
	 */
	private const SCHEMA_MAP_KEYS = [ 'properties', 'patternProperties', 'definitions', '$defs' ];

	/**
	 * JSON schema keywords whose value is a single schema.
	 *
	 * @since 1.2.5
	 *
	 * @var string[]
	 */
	private const SCHEMA_KEYS = [ 'additionalProperties', 'additionalItems', 'items', 'not' ];

	/**
	 * JSON schema keywords whose value is a list of schemas.
	 *
	 * @since 1.2.5
	 *
	 * @var string[]
	 */
	private const SCHEMA_LIST_KEYS = [ 'anyOf', 'allOf', 'oneOf' ];

	/**
	 * JSON schema keywords holding literal data values that must not be rewritten as schemas.
	 *
	 * @since 1.2.5
	 *
	 * @var string[]
	 */
	private const VALUE_KEYS = [ 'default', 'examples', 'enum', 'const' ];

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.2.5
	 *
	 * @param array $prompt Prompt messages.
	 * @phpstan-param list<\WordPress\AiClient\Messages\DTO\Message> $prompt
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When both tools and response_format are set.
	 */
	protected function prepareGenerateTextParams( array $prompt ): array {
		$params = parent::prepareGenerateTextParams( $prompt );

		if ( isset( $params['tools'], $params['response_format'] ) ) {
			throw new \InvalidArgumentException(
				__( 'LM Studio does not support tools (function calling) and JSON output (response_format) in the same request.', 'ai-provider-for-lm-studio' )
			);
		}

		$selected_model = LMStudioSettings::get_selected_model();
		if ( '' !== $selected_model ) {
			$params['model'] = $selected_model;
		}

		return $params;
	}

	/**
	 * {@inheritDoc}
	 *
	 * The base class accepts one function response per message, but the AI Client returns the results of
	 * parallel calls in a single message, so each part is sent as its own message.
	 *
	 * @since 1.2.5
	 *
	 * @param array       $messages          Prompt messages.
	 * @param string|null $system_instruction System instruction.
	 * @phpstan-param list<\WordPress\AiClient\Messages\DTO\Message> $messages
	 * @return list<array<string, mixed>>
	 */
	protected function prepareMessagesParam( array $messages, ?string $system_instruction = null ): array {
		$split_messages = [];

		foreach ( $messages as $message ) {
			$parts = $message->getParts();
			if ( count( $parts ) < 2 || ! $this->hasFunctionResponse( $parts ) ) {
				$split_messages[] = $message;
				continue;
			}

			$other_parts = [];
			foreach ( $parts as $part ) {
				if ( $part->getType()->isFunctionResponse() ) {
					$split_messages[] = new Message( $message->getRole(), [ $part ] );
				} else {
					$other_parts[] = $part;
				}
			}

			if ( [] === $other_parts ) {
				continue;
			}

			$split_messages[] = new Message( $message->getRole(), $other_parts );
		}

		return parent::prepareMessagesParam( $split_messages, $system_instruction );
	}

	/**
	 * {@inheritDoc}
	 *
	 * LM Studio expects the schema wrapped as `{name, schema}`, as in the OpenAI API.
	 *
	 * @since 1.2.5
	 *
	 * @param array<string, mixed>|null $output_schema The output schema.
	 * @return array<string, mixed>
	 */
	protected function prepareResponseFormatParam( ?array $output_schema ): array {
		$schema = empty( $output_schema )
			? [
				'type'       => 'object',
				'properties' => new \stdClass(),
			]
			: $this->encodeSubSchema( $output_schema );

		return [
			'type'        => 'json_schema',
			'json_schema' => [
				'name'   => 'response',
				'schema' => $schema,
			],
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * LM Studio rejects an empty schema or `properties` encoded as `[]`, as an empty PHP array is, and object
	 * parameters without `properties`.
	 *
	 * @since 1.2.5
	 *
	 * @param array $function_declarations The function declarations.
	 * @phpstan-param list<\WordPress\AiClient\Tools\DTO\FunctionDeclaration> $function_declarations
	 * @return list<array<string, mixed>>
	 */
	protected function prepareToolsParam( array $function_declarations ): array {
		$tools = parent::prepareToolsParam( $function_declarations );

		foreach ( $tools as $index => $tool ) {
			$parameters = $tool['function']['parameters'] ?? [];
			if ( ! is_array( $parameters ) || [] === $parameters ) {
				$tools[ $index ]['function']['parameters'] = [
					'type'       => 'object',
					'properties' => new \stdClass(),
				];
				continue;
			}

			$parameters = $this->encodeEmptySchemasAsObjects( $parameters );

			$tools[ $index ]['function']['parameters'] = $parameters;
		}

		return $tools;
	}

	/**
	 * Replaces every empty array that holds a schema or a map of schemas with an object.
	 *
	 * @since 1.2.5
	 *
	 * @param array<mixed> $schema JSON schema.
	 * @return array<mixed>
	 */
	private function encodeEmptySchemasAsObjects( array $schema ): array {
		foreach ( $schema as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			if ( in_array( $key, self::SCHEMA_MAP_KEYS, true ) ) {
				$schema[ $key ] = $this->encodeSchemaMap( $value );
			} elseif ( in_array( $key, self::SCHEMA_LIST_KEYS, true ) ) {
				$schema[ $key ] = array_map( [ $this, 'encodeListItem' ], $value );
			} elseif ( in_array( $key, self::SCHEMA_KEYS, true ) ) {
				$schema[ $key ] = $this->encodeSubSchema( $value );
			} elseif ( ! in_array( $key, self::VALUE_KEYS, true ) ) {
				$schema[ $key ] = $this->encodeEmptySchemasAsObjects( $value );
			}
		}

		if ( 'object' === ( $schema['type'] ?? null ) && ! array_key_exists( 'properties', $schema ) ) {
			$schema['properties'] = new \stdClass();
		}

		return $schema;
	}

	/**
	 * Encodes a map of schemas, such as `properties`, so that it and each empty schema in it are objects.
	 *
	 * @since 1.2.5
	 *
	 * @param array<mixed> $schemas Map of schemas.
	 * @return array<mixed>|\stdClass
	 */
	private function encodeSchemaMap( array $schemas ) {
		if ( [] === $schemas ) {
			return new \stdClass();
		}

		foreach ( $schemas as $name => $schema ) {
			if ( ! is_array( $schema ) ) {
				continue;
			}

			$schemas[ $name ] = $this->encodeSubSchema( $schema );
		}

		return $schemas;
	}

	/**
	 * Encodes one schema in a list such as `anyOf`, sending an empty one as an object.
	 *
	 * @since 1.2.5
	 *
	 * @param mixed $schema JSON schema.
	 * @return mixed
	 */
	private function encodeListItem( $schema ) {
		return is_array( $schema ) ? $this->encodeSubSchema( $schema ) : $schema;
	}

	/**
	 * Encodes a sub-schema, sending an empty one as an object.
	 *
	 * @since 1.2.5
	 *
	 * @param array<mixed> $schema JSON schema.
	 * @return array<mixed>|\stdClass
	 */
	private function encodeSubSchema( array $schema ) {
		return [] === $schema ? new \stdClass() : $this->encodeEmptySchemasAsObjects( $schema );
	}

	/**
	 * Checks whether any of the message parts is a function response.
	 *
	 * @since 1.2.5
	 *
	 * @param \WordPress\AiClient\Messages\DTO\MessagePart[] $parts Message parts.
	 * @return bool
	 */
	private function hasFunctionResponse( array $parts ): bool {
		foreach ( $parts as $part ) {
			if ( $part->getType()->isFunctionResponse() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Decodes empty tool arguments (`{}`) as an object instead of `[]` so WordPress Core's
	 * `! empty( $args )` check does not turn them into `null` for abilities expecting an object.
	 *
	 * @since 1.2.5
	 *
	 * @param array<string, mixed> $tool_call_data The tool call data from the API response.
	 * @return \WordPress\AiClient\Messages\DTO\MessagePart|null The parsed message part for the tool call.
	 */
	protected function parseResponseChoiceMessageToolCallPart( array $tool_call_data ): ?MessagePart {
		$part = parent::parseResponseChoiceMessageToolCallPart( $tool_call_data );
		if ( null === $part ) {
			return null;
		}

		$function_call = $part->getFunctionCall();
		if ( null === $function_call || [] !== $function_call->getArgs() ) {
			return $part;
		}

		return new MessagePart(
			new FunctionCall(
				$function_call->getId(),
				$function_call->getName(),
				new \stdClass()
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.2.5
	 *
	 * @param \WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum $method  The HTTP method.
	 * @param string                                                  $path    The API endpoint path, relative to /v1.
	 * @param array<string, string>                                   $headers The request headers.
	 * @param mixed                                                   $data    The request data.
	 * @return \WordPress\AiClient\Providers\Http\DTO\Request
	 */
	protected function createRequest( HttpMethodEnum $method, string $path, array $headers = [], $data = null ): Request {
		return new Request(
			$method,
			LMStudioProvider::url( 'v1/' . ltrim( $path, '/' ) ),
			$headers,
			$data,
			$this->getRequestOptions()
		);
	}
}
