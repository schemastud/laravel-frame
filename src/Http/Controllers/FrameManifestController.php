<?php

namespace Schemastud\Frame\Http\Controllers;

use Illuminate\Http\Request;
use Schemastud\Frame\Authorization\ResourceAuthorizer;
use Schemastud\Frame\Contracts\FrameNavContributor;
use Schemastud\Frame\Contracts\ResourceAccessGate;
use Schemastud\Frame\Contracts\ResourceRegistry;
use Schemastud\Frame\Registry\ContextBlockFacts;
use Schemastud\Frame\Registry\ContextManifest;
use Schemastud\Frame\Registry\NavManifest;

/**
 * GET /frame/manifest -> { resources: ResourceDefinition[], contexts: {key => block} }
 * (+ { nav, routeContext } where a {@see FrameNavContributor} is bound).
 * Resolves editor wiring for resources the current actor may access; the frontend type
 * IS this projection (generate-once parity). The route applies config('frame.middleware'),
 * and the producer's ResourceAccessGate narrows the resource catalog before contexts
 * or capabilities are evaluated.
 *
 * `contexts` is a top-level map keyed by resource key (byNode pointers are
 * resource-local). Additive: the `resources` shape is unchanged — the JS
 * WidgetContextRegistry reads `contexts[<key>]` for the `{byNode, inherits, known}`
 * block; `byNode` is the client's only carrier of the context map. The embedded
 * `x-stud-widget-contexts` keyword is not for a client: its one reader is server-side,
 * laravel-beam's `CollectionResourceContextNodes`.
 *
 * {@see ContextManifest} is RESOLVED rather than `new`'d so it is handed frame's
 * {@see \Schemastud\Frame\Registry\ContextContributorRegistry}, where each context contributor is registered under a
 * key (frame-foundation 93). In a pure-frame host nothing is registered, and every block here is byte-identical to
 * before.
 *
 * {@see NavManifest} is the same idiom one key over, and it closes a measured gap: `nav` and
 * `routeContext` were emitted by exactly ONE host in the estate, which got them by hand-writing a
 * private copy of this controller. The projection is now reachable from a package; the realm/nav
 * LIST it projects stays host-owned (api-surface-coherence 141/142). Bind nothing and the payload
 * is the same two keys it has always been — asserted, not assumed, in `NavManifestTest`.
 *
 * ## Which resources a manifest lists (herd-frame-convergence 17 Q3)
 *
 * {@see ResourceRegistry::all()} is the addressable set and never looks at this request. This
 * controller reads the mount's realm and passes it in explicitly (Q1b), so a realm manifest carries
 * that realm's own labels, actions and abilities. The two populations are decided HERE:
 *
 *  - a **realm-stamped** mount (a `realm` route default) lists every addressable resource the
 *    {@see ResourceAccessGate} admits, labelled or not — the realm is what scopes reach;
 *  - an **unscoped** mount lists only presented resources ({@see \Schemastud\Frame\Registry\ResourceDefinition::isPresented()}),
 *    then the same gate. With no realm to scope it, widening it to every addressable resource would
 *    turn it into a catalog of everything a user may reach.
 */
class FrameManifestController
{
    public function __invoke(
        Request $request,
        ResourceRegistry $registry,
        ContextManifest $manifest,
        NavManifest $nav,
        ResourceAuthorizer $authorizer,
        ResourceAccessGate $access,
    ): array {
        $resources = [];
        $contexts = [];
        $realm = NavManifest::realmFor($request);

        foreach ($registry->all($realm) as $definition) {
            if ($realm === null && ! $definition->isPresented()) {
                continue;
            }

            if (! $access->allowsResource($definition)) {
                continue;
            }

            $resources[] = $definition;
            // The actor's authorizer puts the ACTOR axis (`can`) on the block, so this response VARIES BY USER: a host
            // caching it must key that cache on the viewer, or it will serve one actor's affordances to another.
            $contexts[$definition->key] = $manifest->forResource(
                $definition->data,
                ContextBlockFacts::forDefinition($definition, $authorizer),
            );
        }

        return [
            'resources' => $resources,
            'contexts' => $contexts,
            // Spreads to NOTHING when no contributor is bound, which is every pure-frame host.
            ...$nav->forRealm($realm),
        ];
    }
}
