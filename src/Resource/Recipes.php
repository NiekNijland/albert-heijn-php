<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Resource;

use NiekNijland\AlbertHeijn\Data\RecipeSearchOptions;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Graphql\Documents;
use NiekNijland\AlbertHeijn\Http\ApiClient;
use NiekNijland\AlbertHeijn\Support\Input;
use NiekNijland\AlbertHeijn\Support\Json;

/**
 * Allerhande recipes through the GraphQL API (the website pages are blocked for automated clients). Results are AH's
 * own JSON; recipe IDs are the numbers in R-R<id> recipe URLs.
 */
final readonly class Recipes
{
    public function __construct(private ApiClient $api) {}

    /**
     * Recipe summaries: {page {total hasNextPage}, correctedSearchTerm, filters, result[]}. Every summary has an id,
     * title and slug; the page for a recipe is /allerhande/recept/R-R<id>/<slug>.
     *
     * @return array<string, mixed>
     */
    public function search(RecipeSearchOptions $options = new RecipeSearchOptions): array
    {
        $data = $this->api->query(Documents::RECIPE_SEARCH, $options->variables());

        return Json::object($data['recipeSearchV2'] ?? null);
    }

    /**
     * The full recipe: ingredients, steps, nutrition, servings and times. Accepts the recipe ID or a recipe URL such
     * as https://www.ah.nl/allerhande/recept/R-R1303275/pasta. An unknown recipe is reason not_found.
     *
     * @return array<string, mixed>
     */
    public function get(int|string $idOrUrl): array
    {
        $id = is_int($idOrUrl) ? Input::id($idOrUrl, 'Recipe IDs') : $this->idFromUrl($idOrUrl);

        $data = $this->api->query(Documents::RECIPE_DETAIL, ['id' => $id], lookup: true);

        if (($data['recipe'] ?? null) === null) {
            throw new AhException(Reason::NotFound, 'AH did not return the requested recipe.');
        }

        return Json::object($data['recipe']);
    }

    /**
     * Search term completions.
     *
     * @return list<string>
     */
    public function suggest(string $query): array
    {
        $data = $this->api->query(Documents::RECIPE_SUGGEST, ['query' => Input::text($query, 'The recipe query')]);
        $suggestions = $data['recipeAutoSuggestions'] ?? null;

        if (! is_array($suggestions) || ! array_is_list($suggestions)) {
            throw AhException::malformed();
        }

        return array_map(Json::string(...), $suggestions);
    }

    /**
     * Related recipes as {id, title}.
     *
     * @return list<array<string, mixed>>
     */
    public function related(int $id): array
    {
        $data = $this->api->query(Documents::RECIPES_RELATED, ['recipeId' => Input::id($id, 'Recipe IDs')]);

        return Json::objects($data['recipesRelatedToRecipe'] ?? null);
    }

    /**
     * Recipes that use a product, as {id, title}.
     *
     * @return list<array<string, mixed>>
     */
    public function forProduct(int $productId): array
    {
        $data = $this->api->query(Documents::RECIPES_FOR_PRODUCT, ['productId' => Input::id($productId, 'Product IDs')]);

        return Json::objects($data['recipeSuggestionsForProductId'] ?? null);
    }

    /**
     * One element per recipe ingredient: {index, optional, ingredient, productSuggestion}. productSuggestion is null
     * for pantry items; otherwise it names the product and the number of packs to buy. Nothing is added to a basket.
     * $servings scales the quantities (the recipe's own servings by default).
     *
     * @return list<array<string, mixed>>
     */
    public function ingredientProducts(int $id, ?int $servings = null): array
    {
        $options = ['recipeId' => Input::id($id, 'Recipe IDs')];

        if ($servings !== null) {
            $options['numberOfServings'] = Input::range($servings, 1, 100, 'The number of servings');
        }

        $data = $this->api->query(Documents::RECIPE_SHOPPABLE, ['o' => $options]);

        return Json::objects($data['recipeProductSuggestionsV2'] ?? null);
    }

    private function idFromUrl(string $url): int
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        $scheme = is_array($parts) ? ($parts['scheme'] ?? null) : null;
        $path = is_array($parts) ? ($parts['path'] ?? null) : null;

        if (! is_string($path) || ($host !== null && (! in_array($host, ['www.ah.nl', 'ah.nl'], true) || ! in_array($scheme, ['http', 'https'], true))) || preg_match('~^/allerhande/recept/R-R([1-9][0-9]{0,9})(?:/[^/]*)?/?$~D', $path, $match) !== 1) {
            throw AhException::invalidArgument('Supply a recipe ID or an AH recipe URL (/allerhande/recept/R-R<id>/...).');
        }

        return Input::id((int) $match[1], 'Recipe IDs');
    }
}
