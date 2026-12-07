<?php

namespace Schemastud\Frame\Tests;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Schemastud\Frame\Routing\FrameRoutes;

/**
 * `FrameRoutes::socket()` is the realm-blind primitive a host (or beam-ux's realm macro) mounts a second
 * socket with: a prefix, a name root, opaque route defaults and the caller's middleware. A read-only
 * socket has no write verb at all, and `filters: false` leaves the filter sub-routes unregistered.
 */
class ResourceSocketMountTest extends TestCase
{
    private const READ = [
        'reader/manifest',
        'reader/resources/{resource}',
        'reader/resources/{resource}/schema',
        'reader/resources/{resource}/actions/{action}/schema',
        'reader/resources/{resource}/records/{id}',
        'reader/resources/{resource}/summary',
    ];

    private const FILTERS = [
        'reader/resources/{resource}/filters/schema',
        'reader/resources/{resource}/filters/options/{ref}',
        'reader/resources/{resource}/filters/variants',
        'reader/resources/{resource}/filters/{variant}/schema',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        app('router')->setRoutes(new RouteCollection);
    }

    /** @return list<Route> */
    private function mounted(): array
    {
        return array_values(array_filter(
            app('router')->getRoutes()->getRoutes(),
            fn (Route $route): bool => str_starts_with($route->uri(), 'reader/'),
        ));
    }

    public function test_a_read_only_socket_registers_only_get_routes_stamped_with_the_defaults(): void
    {
        FrameRoutes::socket('reader', 'frame.reader.', ['realm' => 'site'], ['web'], readOnly: true);

        $routes = $this->mounted();
        $this->assertEqualsCanonicalizing([...self::READ, ...self::FILTERS], array_map(fn (Route $r): string => $r->uri(), $routes));
        foreach ($routes as $route) {
            $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            $this->assertSame(['realm' => 'site'], $route->defaults, $route->uri());
            $this->assertSame(['web'], $route->gatherMiddleware(), $route->uri());
            $this->assertStringStartsWith('frame.reader.', (string) $route->getName());
        }

        $this->get('/reader/manifest')->assertOk();
        $this->postJson('/reader/resources/anything', [])->assertStatus(405);
        $this->putJson('/reader/resources/anything/records/1', [])->assertStatus(405);
        $this->deleteJson('/reader/resources/anything/records/1')->assertStatus(405);
    }

    public function test_a_socket_without_filters_has_no_filter_sub_routes(): void
    {
        FrameRoutes::socket('reader', 'frame.reader.', ['realm' => 'site'], ['web'], readOnly: true, filters: false);

        $this->assertEqualsCanonicalizing(self::READ, array_map(fn (Route $r): string => $r->uri(), $this->mounted()));
        $this->getJson('/reader/resources/anything/filters/schema')->assertNotFound();
        $this->getJson('/reader/resources/anything/filters/options/status')->assertNotFound();
        $this->getJson('/reader/resources/anything/filters/variants')->assertNotFound();
    }

    public function test_a_read_write_socket_matches_the_configured_root_verb_set(): void
    {
        FrameRoutes::socket('reader', 'frame.reader.', ['realm' => 'user'], ['web']);

        $methods = collect($this->mounted())->mapWithKeys(fn (Route $r): array => [implode('|', $r->methods()).' '.$r->uri() => true]);
        foreach (['POST reader/resources/{resource}', 'PUT reader/resources/{resource}/records/{id}', 'DELETE reader/resources/{resource}/records/{id}'] as $write) {
            $this->assertTrue($methods->has($write), $write);
        }
        $this->assertCount(count(self::READ) + count(self::FILTERS) + 3, $this->mounted());
        $match = app('router')->getRoutes()->match(Request::create('/reader/resources/songs', 'POST'));
        $this->assertSame(['realm' => 'user'], $match->defaults);
    }

    public function test_mounting_the_same_socket_twice_adds_nothing_and_an_empty_prefix_refuses(): void
    {
        FrameRoutes::socket('reader', 'frame.reader.', ['realm' => 'site'], ['web'], readOnly: true, filters: false);
        $count = count(app('router')->getRoutes());
        FrameRoutes::socket('reader', 'frame.reader.', ['realm' => 'site'], ['web'], readOnly: true, filters: false);
        $this->assertCount($count, app('router')->getRoutes());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Frame socket prefix must not be empty');
        FrameRoutes::socket('/', 'frame.empty.');
    }
}
