<?php

namespace Schemastud\Frame\Tests;

use Schemastud\Frame\Contracts\ResourceAccessGate;
use Schemastud\Frame\Contracts\ResourceRegistry;
use Schemastud\Frame\Http\Controllers\FrameManifestController;
use Schemastud\Frame\Registry\InMemoryResourceRegistry;
use Schemastud\Frame\Registry\NavMetadata;
use Schemastud\Frame\Registry\ResourceDefinition;
use Schemastud\Frame\Tests\Fixtures\SampleModel;
use Schemastud\Frame\Tests\Fixtures\SampleResourceData;

/**
 * herd-frame-convergence 17 Q3: which resources a manifest lists, now that {@see ResourceRegistry::all()}
 * is the request-independent addressable set.
 *
 * The registry here is a plain {@see InMemoryResourceRegistry} whose `all()` returns all four definitions
 * on every request, so the only thing that can narrow the payload is the controller itself. Before this
 * ticket, beam's adapter narrowed it by sniffing the route; a controller that dropped its own filter would
 * now list the unlabelled resources on the unscoped mount, and the first test fails.
 *
 * Four resources, one per cell of {presented, unlabelled} × {admitted, refused}, so each assertion has a
 * control beside it.
 */
class ManifestPopulationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ResourceRegistry::class, (new InMemoryResourceRegistry)
            ->register($this->definition('posts', 'Posts'))
            ->register($this->definition('ledger', ''))
            ->register($this->definition('vault', 'Vault'))
            ->register($this->definition('audit-trail', '')));

        // The realm-entitlement stand-in: the actor may not reach `vault` or `audit-trail`.
        $this->app->instance(ResourceAccessGate::class, new class implements ResourceAccessGate
        {
            public function allowsResource(ResourceDefinition $definition): bool
            {
                return ! in_array($definition->key, ['vault', 'audit-trail'], true);
            }
        });

        $this->app['router']
            ->get('probe/tenant/manifest', FrameManifestController::class)
            ->defaults('realm', 'tenant');
    }

    public function test_an_unscoped_manifest_stays_presented_only_then_the_gate(): void
    {
        $keys = $this->keysAt('/frame/manifest');

        $this->assertSame(['posts'], $keys);
    }

    public function test_a_realm_manifest_lists_every_addressable_resource_the_gate_admits(): void
    {
        $response = $this->getJson('probe/tenant/manifest')->assertOk();

        // The unlabelled resource the actor may reach is listed, with its context block; the labelled one is
        // the paired control.
        $this->assertSame(['posts', 'ledger'], $this->keysOf($response->json('resources')));
        $this->assertSame(['posts', 'ledger'], array_keys($response->json('contexts')));
        $this->assertSame('', $response->json('resources.1.nav.label'), 'Listed as declared: no label is invented on the wire.');

        // Neither refused resource is listed, labelled or not.
        $this->assertNotContains('vault', $this->keysOf($response->json('resources')));
        $this->assertNotContains('audit-trail', $this->keysOf($response->json('resources')));
    }

    /** @return list<string> */
    private function keysAt(string $uri): array
    {
        return $this->keysOf($this->getJson($uri)->assertOk()->json('resources'));
    }

    /**
     * @param  list<array{key: string}>  $resources
     * @return list<string>
     */
    private function keysOf(array $resources): array
    {
        return array_map(fn (array $resource): string => $resource['key'], $resources);
    }

    private function definition(string $key, string $label): ResourceDefinition
    {
        return new ResourceDefinition(
            key: $key,
            model: SampleModel::class,
            data: SampleResourceData::class,
            creatable: true,
            query: null,
            editData: null,
            policy: null,
            nav: new NavMetadata(label: $label),
        );
    }
}
