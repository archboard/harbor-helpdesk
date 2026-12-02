<?php

use App\Actions\Api\BuildOpenApiSpec;
use App\Data\Tickets\UpdateTicketData;
use App\Enums\WorkspaceRole;
use App\Http\Attributes\ApiBody;
use App\Models\User;
use App\Support\DataSchema;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return list<LaravelRoute>
 */
function apiV1Routes(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (LaravelRoute $route): bool => str_starts_with($route->uri(), 'api/v1/'),
    ));
}

function openApiPath(LaravelRoute $route): string
{
    return str_replace('?}', '}', substr($route->uri(), strlen('api/v1')));
}

/**
 * @param  array<string, mixed>  $node
 * @return list<string>
 */
function openApiRefs(array $node): array
{
    $refs = [];

    array_walk_recursive($node, function (mixed $value, string|int $key) use (&$refs): void {
        if ($key === '$ref') {
            $refs[] = $value;
        }
    });

    return $refs;
}

beforeEach(function () {
    config(['harbor.multitenant' => true, 'harbor.domain' => 'harbor.test']);
});

test('serves the spec without authentication, on any host', function () {
    $spec = $this->getJson('http://harbor.test/api/v1/openapi.json')->assertOk()->json();

    expect($spec['openapi'])->toBe('3.1.0')
        ->and($spec['servers'][0]['url'])->toBe('http://harbor.test/api/v1')
        ->and($spec['paths']['/openapi.json']['get']['security'])->toBe([]);
});

test('describes every api/v1 route', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->json();

    foreach (apiV1Routes() as $route) {
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            expect($spec['paths'])->toHaveKey(openApiPath($route))
                ->and($spec['paths'][openApiPath($route)])->toHaveKey(strtolower($method));
        }
    }
});

test('gives every POST, PUT and PATCH route a request body or marks it bodiless', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->json();

    foreach (apiV1Routes() as $route) {
        foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH']) as $method) {
            $hasBody = isset($spec['paths'][openApiPath($route)][strtolower($method)]['requestBody']);
            $bodiless = ($attribute = (new ReflectionMethod(...app(BuildOpenApiSpec::class)->action($route)))->getAttributes(ApiBody::class)[0] ?? null)
                && $attribute->newInstance()->class === null && $attribute->newInstance()->schema === [];

            expect($hasBody || $bodiless)->toBeTrue("{$method} {$route->uri()} has neither #[ApiBody(...)] nor a bodiless #[ApiBody]");
        }
    }
});

test('documents the ticket update body from its input Data class', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->json();

    expect($spec['paths']['/tickets/{ticket}']['patch']['requestBody']['content']['application/json']['schema'])
        ->toEqual(JsonSchema::object(DataSchema::for(UpdateTicketData::class))->toArray());
});

test('lists OAuth2 and bearer security schemes', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->json();

    expect($spec['components']['securitySchemes'])->toHaveKeys(['oauth2', 'bearer'])
        ->and($spec['components']['securitySchemes']['oauth2']['type'])->toBe('oauth2')
        ->and($spec['components']['securitySchemes']['oauth2']['flows']['authorizationCode'])
        ->toMatchArray(['authorizationUrl' => '/oauth/authorize', 'tokenUrl' => '/oauth/token'])
        ->and($spec['components']['securitySchemes']['bearer'])->toMatchArray(['type' => 'http', 'scheme' => 'bearer'])
        ->and($spec['security'])->toBe([['oauth2' => []], ['bearer' => []]]);
});

test('resolves every schema reference to a component', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->json();

    foreach (openApiRefs($spec) as $ref) {
        expect(data_get($spec, str_replace(['#/', '/'], ['', '.'], $ref)))->not->toBeNull("{$ref} points at nothing");
    }

    expect($spec['components']['schemas']['TicketData']['properties'])->toHaveKeys(['id', 'status', 'requester'])
        ->and($spec['components']['schemas']['TicketData']['required'])->toContain('id')->not->toContain('requester');
});

test('exports the spec to a file with a relative server', function () {
    $path = tempnam(sys_get_temp_dir(), 'openapi');

    $this->artisan('api:spec', ['path' => $path])->assertSuccessful();

    $served = $this->getJson('http://harbor.test/api/v1/openapi.json')->json();

    expect(json_decode(file_get_contents($path), true))
        ->toEqual(['servers' => [['url' => '/api/v1']]] + $served);

    unlink($path);
});

test('leaves items out of an array property whose item type it cannot read', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->json();

    expect($spec['components']['schemas']['AutomationRunData']['properties']['log'])->toBe(['type' => 'array']);
});

test('shows the API reference to guests, on any host', function () {
    $this->get('http://harbor.test/api/docs')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('api/Reference'))
        ->assertSee('<link rel="service-desc" type="application/openapi+json" href="http://harbor.test/api/v1/openapi.json">', false)
        ->assertSee('<noscript>', false);
});

test('documents the pagination links and meta the API returns', function () {
    ['workspace' => $workspace] = acmeWithAgent();
    $admin = User::factory()->create();
    $workspace->users()->attach($admin, ['role' => WorkspaceRole::ADMIN]);
    actAs($admin, $workspace);
    $schemas = $this->getJson('/api/v1/openapi.json')->json('components.schemas');

    $page = $this->getJson('http://acme.harbor.test/api/v1/contacts')->assertOk()->json();
    $cursorPage = $this->getJson('http://acme.harbor.test/api/v1/ticket-events')->assertOk()->json();

    expect(array_keys($page['meta']))->toEqualCanonicalizing($schemas['PaginationMeta']['required'])
        ->and(array_keys($page['links'][0]))->toEqualCanonicalizing(array_keys($schemas['PaginationLink']['properties']))
        ->and(array_keys($cursorPage['meta']))->toEqualCanonicalizing($schemas['CursorPaginationMeta']['required'])
        ->and($cursorPage['links'])->toBe([]);
});

test('points page and cursor lists at their own meta', function () {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths['/contacts']['get']['responses']['200']['content']['application/json']['schema']['properties']['meta'])
        ->toBe(['$ref' => '#/components/schemas/PaginationMeta'])
        ->and($paths['/ticket-events']['get']['responses']['200']['content']['application/json']['schema']['properties']['meta'])
        ->toBe(['$ref' => '#/components/schemas/CursorPaginationMeta']);
});

test('lists the error responses each operation can return', function () {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect(array_keys($paths['/contacts/{contact}']['get']['responses']))->toBe([200, 401, 403, 404, 429])
        ->and(array_keys($paths['/contacts']['post']['responses']))->toBe([201, 401, 403, 422, 429])
        ->and(array_keys($paths['/openapi.json']['get']['responses']))->toBe([200, 429])
        ->and($paths['/contacts']['post']['responses']['422'])->toBe(['$ref' => '#/components/responses/ValidationFailed']);
});

test('documents the error bodies the API returns', function () {
    ['workspace' => $workspace, 'agent' => $agent] = acmeWithAgent();
    $schemas = $this->getJson('/api/v1/openapi.json')->json('components.schemas');

    $unauthenticated = $this->getJson('http://acme.harbor.test/api/v1/contacts')->assertUnauthorized()->json();
    actAs($agent, $workspace);
    $invalid = $this->postJson('http://acme.harbor.test/api/v1/contacts', [])->assertUnprocessable()->json();

    expect(array_keys($unauthenticated))->toBe($schemas['Error']['required'])
        ->and(array_keys($invalid))->toEqualCanonicalizing($schemas['ValidationError']['required']);
});
