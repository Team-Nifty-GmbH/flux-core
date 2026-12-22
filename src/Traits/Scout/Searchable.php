<?php

namespace FluxErp\Traits\Scout;

use FluxErp\Settings\SearchSettings;
use FluxErp\Support\Scout\ScoutCustomize;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Scout\Builder;
use Laravel\Scout\Searchable as BaseSearchable;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Throwable;

trait Searchable
{
    use BaseSearchable {
        BaseSearchable::search as protected baseScoutSearch;
    }

    // The most a document template renders into the embedded text, about a page; Meilisearch cuts the rest.
    public const int EMBEDDER_DOCUMENT_TEMPLATE_MAX_BYTES = 4000;

    /**
     * The Meilisearch embedders derived from SearchSettings, or null when semantic search is off.
     */
    public static function scoutEmbedders(): ?array
    {
        if (config('scout.driver') !== 'meilisearch') {
            return null;
        }

        return ($search = static::activeSearchSettings())
            ? ['default' => static::embedderDefinition($search)]
            : null;
    }

    public static function scoutIndexSettings(): ?array
    {
        return config('scout.' . config('scout.driver') . '.index-settings.' . static::class) ?: null;
    }

    /**
     * The embedding of a search query from the configured embedder, so several hybrid searches can
     * share it. Null when semantic search is off or the embedder does not answer in time.
     */
    public static function scoutQueryVector(string $query): ?array
    {
        if (
            config('scout.driver') !== 'meilisearch'
            || ! $search = static::activeSearchSettings()
        ) {
            return null;
        }

        try {
            return Http::when(
                $search->embedder_api_key,
                fn (PendingRequest $request, string $key) => $request->withToken($key)
            )
                ->timeout(config('flux.meilisearch.timeout'))
                ->post(
                    $search->embedder_url,
                    [
                        'model' => $search->embedder_model,
                        'input' => [$query],
                    ]
                )
                ->throw()
                ->json('data.0.embedding');
        } catch (Throwable) {
            return null;
        }
    }

    public static function search($query = '', $callback = null): Builder
    {
        $builder = static::baseScoutSearch($query, $callback);

        // Semantic search: turn the keyword query into a hybrid (keyword + vector) query.
        if (config('scout.driver') === 'meilisearch' && $search = static::activeSearchSettings()) {
            $options = [
                'hybrid' => [
                    'embedder' => 'default',
                    'semanticRatio' => $search->semantic_ratio,
                ],
            ];

            // Drop hits scoring below the configured relevance threshold; 0 disables the cut.
            if (($search->semantic_score_threshold ?? 0) > 0) {
                $options['rankingScoreThreshold'] = $search->semantic_score_threshold;
            }

            // options() replaces, so merge to preserve any caller-provided options.
            $builder->options(array_merge($builder->options ?? [], $options));
        }

        return $builder;
    }

    /**
     * The active SearchSettings when semantic search is usable, otherwise null.
     */
    protected static function activeSearchSettings(): ?SearchSettings
    {
        try {
            $search = app(SearchSettings::class);

            if (! $search->semantic_search_enabled || $search->embedder_url === '') {
                return null;
            }
        } catch (MissingSettings) {
            // Settings not migrated yet -> behave as if semantic search is off.
            return null;
        }

        return $search;
    }

    protected static function embedderDefinition(SearchSettings $search): array
    {
        $definition = [
            'source' => 'rest',
            'url' => $search->embedder_url,
            'apiKey' => $search->embedder_api_key,
            // ponytail: dimensions must match the embedding model's output, customer-tunable knob
            'dimensions' => $search->embedder_dimensions,
            'request' => [
                'model' => $search->embedder_model,
                'input' => ['{{text}}', '{{..}}'],
            ],
            // The '{{..}}' repetition marker must appear in both request and response
            // when batching; without it Meilisearch rejects the embedder with
            // "response has a single embedding, but request has multiple texts to embed".
            'response' => [
                'data' => [['embedding' => '{{embedding}}'], '{{..}}'],
            ],
        ];

        if ($template = static::embedderDocumentTemplate()) {
            $definition['documentTemplate'] = $template;
            $definition['documentTemplateMaxBytes'] = static::EMBEDDER_DOCUMENT_TEMPLATE_MAX_BYTES;
        }

        return $definition;
    }

    /**
     * What the embedder reads of a document, as a Meilisearch liquid template over its fields (doc.<field>). Null
     * keeps Meilisearch's default: every searchable field, cut after 400 bytes, which on a model with ids, numbers
     * and dates up front leaves little of the text that carries the meaning.
     */
    protected static function embedderDocumentTemplate(): ?string
    {
        return null;
    }

    public function toSearchableArray(): array
    {
        return ScoutCustomize::make($this)->toSearchableArray();
    }
}
