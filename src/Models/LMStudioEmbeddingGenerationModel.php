<?php
/**
 * LM Studio Embedding Generation Model.
 *
 * @package rtCamp\AIProviderForLMStudio
 *
 * @since 1.3.0
 */

declare( strict_types=1 );

namespace rtCamp\AIProviderForLMStudio\Models;

use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Util\ResponseUtil;
use WordPress\AiClient\Providers\Models\EmbeddingGeneration\Contracts\EmbeddingGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Embedding;
use WordPress\AiClient\Results\DTO\EmbeddingResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use rtCamp\AIProviderForLMStudio\Plugin;
use rtCamp\AIProviderForLMStudio\Provider\LMStudioProvider;

/**
 * Class for an LM Studio embedding generation model.
 *
 * Uses LM Studio's OpenAI-compatible /v1/embeddings endpoint.
 *
 * @since 1.3.0
 *
 * @phpstan-type EmbeddingData array{embedding?: list<float|int>, index?: int}
 * @phpstan-type UsageData array{prompt_tokens?: int, total_tokens?: int}
 * @phpstan-type ResponseData array{id?: string, data?: list<EmbeddingData>, usage?: UsageData}
 */
class LMStudioEmbeddingGenerationModel extends AbstractApiBasedModel implements EmbeddingGenerationModelInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.3.0
	 *
	 * @param array $inputs The inputs to embed, one embedding generated per input.
	 * @phpstan-param list<\WordPress\AiClient\Messages\DTO\MessagePart> $inputs
	 * @return \WordPress\AiClient\Results\DTO\EmbeddingResult Result containing one embedding per input, in input order.
	 * @throws \WordPress\AiClient\Common\Exception\InvalidArgumentException When the inputs or custom options are invalid.
	 * @throws \WordPress\AiClient\Providers\Http\Exception\ResponseException When LM Studio returns an invalid response payload.
	 */
	public function generateEmbeddingResult( array $inputs ): EmbeddingResult {
		$params  = $this->prepareGenerateEmbeddingsParams( $inputs );
		$request = $this->createRequest(
			HttpMethodEnum::POST(),
			'/v1/embeddings',
			[ 'Content-Type' => 'application/json' ],
			$params
		);

		$request  = $this->getRequestAuthentication()->authenticateRequest( $request );
		$response = Plugin::with_lmstudio_http_context(
			function () use ( $request ): Response {
				return $this->getHttpTransporter()->send( $request );
			}
		);

		ResponseUtil::throwIfNotSuccessful( $response );

		return $this->parseResponseToEmbeddingResult( $response );
	}

	/**
	 * Prepares parameters for LM Studio's /v1/embeddings endpoint.
	 *
	 * @since 1.3.0
	 *
	 * @param array $inputs The inputs to generate embeddings for.
	 * @phpstan-param list<\WordPress\AiClient\Messages\DTO\MessagePart> $inputs
	 * @return array<string, mixed> The parameters for the API request.
	 * @throws \WordPress\AiClient\Common\Exception\InvalidArgumentException When inputs or custom options are invalid.
	 */
	protected function prepareGenerateEmbeddingsParams( array $inputs ): array {
		if ( ! array_is_list( $inputs ) ) {
			throw new \WordPress\AiClient\Common\Exception\InvalidArgumentException( 'Embedding input must be provided as a list of message parts.' );
		}

		if ( empty( $inputs ) ) {
			throw new \WordPress\AiClient\Common\Exception\InvalidArgumentException( 'The API requires at least one prompt.' );
		}

		$texts = [];
		foreach ( $inputs as $index => $part ) {
			if ( ! $part instanceof MessagePart ) {
				throw new \WordPress\AiClient\Common\Exception\InvalidArgumentException(
					sprintf( 'Embedding input at index %d must be a MessagePart.', (int) $index )
				);
			}

			if ( ! $part->getType()->isText() ) {
				throw new \WordPress\AiClient\Common\Exception\InvalidArgumentException(
					sprintf( 'LM Studio embedding input at index %d must be a text part.', (int) $index )
				);
			}

			$text = $part->getText();
			if ( null === $text || '' === trim( $text ) ) {
				throw new \WordPress\AiClient\Common\Exception\InvalidArgumentException(
					sprintf( 'LM Studio embedding input at index %d must contain non-empty text.', (int) $index )
				);
			}

			$texts[] = $text;
		}

		$params = [
			'model' => $this->metadata()->getId(),
			'input' => $texts,
		];

		$dimensions = $this->getConfig()->getDimensions();
		if ( null !== $dimensions ) {
			$params['dimensions'] = $dimensions;
		}

		foreach ( $this->getConfig()->getCustomOptions() as $key => $value ) {
			if ( isset( $params[ $key ] ) ) {
				throw new \WordPress\AiClient\Common\Exception\InvalidArgumentException(
					sprintf(
						'The custom option "%s" conflicts with an existing parameter.',
						(string) $key
					)
				);
			}

			$params[ $key ] = $value;
		}

		return apply_filters( 'ai_provider_for_lm_studio_embedding_generation_params', $params );
	}

	/**
	 * Creates a request for embedding generation.
	 *
	 * @since 1.3.0
	 *
	 * @param \WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum $method  The HTTP method.
	 * @param string                                                  $path    The API endpoint path.
	 * @param array<string, string|list<string>>                      $headers The request headers.
	 * @param array<string, mixed>|string|null                        $data    The request body data.
	 * @return \WordPress\AiClient\Providers\Http\DTO\Request The prepared request.
	 */
	protected function createRequest(
		HttpMethodEnum $method,
		string $path,
		array $headers = [],
		$data = null
	): Request {
		$path = '/' . ltrim( $path, '/' );
		$url  = LMStudioProvider::url( $path );

		return new Request(
			$method,
			$url,
			$headers,
			$data,
			$this->prepareRequestOptionsForEmbeddingGeneration()
		);
	}

	/**
	 * Parses the response from LM Studio's /v1/embeddings endpoint into an EmbeddingResult.
	 *
	 * @since 1.3.0
	 *
	 * @param \WordPress\AiClient\Providers\Http\DTO\Response $response The HTTP response.
	 * @return \WordPress\AiClient\Results\DTO\EmbeddingResult The parsed embedding result.
	 * @throws \WordPress\AiClient\Providers\Http\Exception\ResponseException When the response cannot be parsed.
	 */
	protected function parseResponseToEmbeddingResult( Response $response ): EmbeddingResult {
		/** @var ResponseData|null $response_data */
		$response_data = $response->getData();
		if ( ! is_array( $response_data ) ) {
			throw \WordPress\AiClient\Providers\Http\Exception\ResponseException::fromInvalidData(
				$this->providerMetadata()->getName(),
				'body',
				'Response is not a JSON object.'
			);
		}

		if ( ! isset( $response_data['data'] ) || empty( $response_data['data'] ) ) {
			throw \WordPress\AiClient\Providers\Http\Exception\ResponseException::fromMissingData( $this->providerMetadata()->getName(), 'data' );
		}

		if ( ! is_array( $response_data['data'] ) || ! array_is_list( $response_data['data'] ) ) {
			throw \WordPress\AiClient\Providers\Http\Exception\ResponseException::fromInvalidData(
				$this->providerMetadata()->getName(),
				'data',
				'The value must be an indexed array.'
			);
		}

		$embeddings = [];
		foreach ( $response_data['data'] as $index => $embedding_data ) {
			if (
				! is_array( $embedding_data ) ||
				! isset( $embedding_data['embedding'] ) ||
				! is_array( $embedding_data['embedding'] )
			) {
				throw \WordPress\AiClient\Providers\Http\Exception\ResponseException::fromInvalidData(
					$this->providerMetadata()->getName(),
					"data[{$index}].embedding",
					'The value must be an embedding vector.'
				);
			}

			$vector = array_values( array_map( 'floatval', $embedding_data['embedding'] ) );
			if ( empty( $vector ) ) {
				throw \WordPress\AiClient\Providers\Http\Exception\ResponseException::fromInvalidData(
					$this->providerMetadata()->getName(),
					"data[{$index}].embedding",
					'The embedding vector must not be empty.'
				);
			}

			$embeddings[] = new Embedding(
				$vector,
				count( $vector )
			);
		}

		$usage           = isset( $response_data['usage'] ) && is_array( $response_data['usage'] ) ? $response_data['usage'] : [];
		$prompt_tokens   = isset( $usage['prompt_tokens'] ) && is_numeric( $usage['prompt_tokens'] ) ? (int) $usage['prompt_tokens'] : 0;
		$total_tokens    = isset( $usage['total_tokens'] ) && is_numeric( $usage['total_tokens'] ) ? (int) $usage['total_tokens'] : $prompt_tokens;
		$token_usage     = new TokenUsage( $prompt_tokens, 0, $total_tokens );
		$additional_data = $response_data;
		unset( $additional_data['id'], $additional_data['data'], $additional_data['usage'] );

		$id = isset( $response_data['id'] ) && is_string( $response_data['id'] ) ? $response_data['id'] : '';

		return new EmbeddingResult(
			$id,
			$embeddings,
			count( $embeddings[0]->getValues() ),
			$token_usage,
			$this->providerMetadata(),
			$this->metadata(),
			$additional_data
		);
	}

	/**
	 * Prepares request options for embedding generation.
	 *
	 * LM Studio may need extra time when loading an embedding model into memory,
	 * so use a longer default timeout than the transport default.
	 *
	 * @since 1.3.0
	 *
	 * @return \WordPress\AiClient\Providers\Http\DTO\RequestOptions
	 */
	private function prepareRequestOptionsForEmbeddingGeneration(): RequestOptions {
		$existing_options = $this->getRequestOptions();
		$options_array    = null !== $existing_options ? $existing_options->toArray() : [];

		if ( ! isset( $options_array['timeout'] ) ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- Local model warm-up can exceed the default HTTP timeout.
			$options_array['timeout'] = 180.0;
		}

		if ( ! isset( $options_array['connectTimeout'] ) ) {
			$options_array['connectTimeout'] = 10.0;
		}

		return RequestOptions::fromArray( $options_array );
	}
}
