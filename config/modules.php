<?php

// Story 0013 — declarative sidebar module registry, consumed by
// resources/views/components/sidebar-nav.blade.php. Split into `groups` and
// `items` so the shipped "Settings" expandable group's icon/expand-on-route
// behaviour survives the gating retrofit -- see
// ai-spec/tasks/done/0013-sidebar-module-gating-ui.md. Story 0080 adds a
// third array, `clusters` (see below) -- the flat "Platform" group task 0013
// introduced is retired by that story.
//
// Scope boundary: this file is NOT the permission catalog. The catalog --
// every permission across all epics, most with no screen yet -- is owned by
// database/seeders/RolePermissionSeeder.php. This file lists only entries
// that have a real route to link to today; a later epic appends a line when
// its screen ships, not when its permissions are seeded.
//
// A registry entry's `permissions` must be exactly the ability its route's
// `can:` middleware enforces -- never a broader or related set. `users` is
// ['users.view'] because routes/users.php gates users.index on exactly
// can:users.view; `roles` is ['roles.manage'] because routes/roles.php gates
// roles.index on exactly can:roles.manage. A broader list would show an
// entry to a role the route itself then 403s -- see
// docs/architecture/authorization.md's "copyable module-gate pattern" ⚠️.
//
// BEFORE ADDING A NEW ENTRY: place it under the top-level group the PRD's
// dashboard mockup assigns it to (docs/PRD/PRD.md's "Design reference & the
// dashboard shell", docs/PRD/images/01-inicio.png) -- do not default to a
// flat catch-all group just because it needs no new group. When the new
// entry is a SUB-RESOURCE of an already-shipped module (a second screen for
// the same conceptual module -- e.g. a type/category/attribute editor for an
// existing catalog), nest it under that module's own cluster instead of
// adding it as a flat sibling. Five prior additions did the opposite and
// that is exactly the drift docs/architecture/authorization.md's sidebar-
// registry rule #6 and ai-spec/tasks/done/0080-sidebar-navigation-
// grouping-and-nesting.md exist to close -- read both before appending an
// entry.
//
// Story 0080 -- the registry grows a THIRD flat sibling array, `clusters`, to
// express one level of nesting (a cluster renders inside its own `group`'s
// slot, and an item nests inside a cluster via `cluster` instead of `group`).
// `items` stays FLAT -- no nested `children` array anywhere -- so every
// existing and future drift guard iterating config('modules.items') already
// covers every item regardless of nesting depth; see
// docs/architecture/authorization.md's sidebar-registry section and
// ai-spec/tasks/done/0080-sidebar-navigation-grouping-and-nesting.md D-1.
//
// Each item carries two mutually exclusive, independently-nullable keys:
//   group === null, cluster === null  -> bare top-level item, no wrapper (D-2)
//   group === set,  cluster === null  -> direct child of that group (unchanged)
//   group === null, cluster === set   -> nested inside that cluster, which
//                                        itself renders inside the cluster's
//                                        own `group`
//
// A `clusters` entry carries no `route` and no `permissions` of its own -- it
// is purely presentational, and its expand/current state is DERIVED from its
// visible children's `current_when` values at render time (D-3), never a
// separately-maintained `expanded_when` pattern -- which is why a `clusters`
// entry has one fewer key than a `groups` entry.
//
// No closures anywhere in this file -- it must survive `config:cache`.
return [
    'groups' => [
        // Story 0080 -- `platform` is RETIRED (not merely emptied): once
        // Dashboard/Users became bare top-level items (D-2) and the three
        // products-family items moved into the `products` cluster (D-4),
        // nothing referenced this group any more, so the key itself is
        // removed from the registry and both lang files, per the
        // registry-mirroring rule (naming.md) and D-4's own instruction.
        //
        // `store` is declared BEFORE `settings` -- array order is render
        // order (the same `foreach (config('modules.groups') as ...)` loop
        // sidebar-nav.blade.php has always used), and D-1's own target shape
        // lists `store` first too, matching the PRD mockup's top-to-bottom
        // reading: ungrouped Dashboard/Users, then Store, then Settings.
        'store' => [
            'heading' => 'navigation.groups.store',
            'icon' => 'building-storefront',
            'expandable' => false,
            'expanded_when' => null,
            'class' => null,
        ],
        // Story 0060 -- the first Blog screen (tags) creates the `content` group, per story 0080's
        // D-4/D-5: Content is reserved for Blog and its sub-resources. Stories 0062 (categories) and
        // 0063 (posts) append `items.*` entries with `cluster: 'blog'` and declare neither a new
        // group nor a new cluster. Declared after `store` and before `settings` -- array order is
        // render order.
        'content' => [
            'heading' => 'navigation.groups.content',
            'icon' => 'newspaper',
            'expandable' => false,
            'expanded_when' => null,
            'class' => null,
        ],
        'settings' => [
            'heading' => 'navigation.groups.settings',
            'icon' => 'cog-6-tooth',
            'expandable' => true,
            'expanded_when' => 'roles.*',   // route-name pattern passed to request()->routeIs()
            'class' => null,
        ],
    ],
    'clusters' => [
        // Story 0080 -- Products, Product Categories and Product Attribute
        // Types are facets of one catalog concern; nested here instead of
        // three flat `store` siblings (D-1/D-4).
        'products' => [
            'group' => 'store',
            'label' => 'navigation.clusters.products',
            'icon' => 'cube',
        ],
        // Story 0080 -- Sales Regions today; Shipping (story 0034) joins here, exactly as
        // this comment's own forward note predicted.
        'store_settings' => [
            'group' => 'store',
            'label' => 'navigation.clusters.store_settings',
            'icon' => 'adjustments-horizontal',
        ],
        // Story 0060 -- Blog tags today; categories (0062) and posts (0063) join here. Purely
        // presentational, like every cluster: no route and no permissions of its own.
        'blog' => [
            'group' => 'content',
            'label' => 'navigation.clusters.blog',
            'icon' => 'document-text',
        ],
    ],
    'items' => [
        // Story 0080 D-2 -- Dashboard and Users are bare top-level items now,
        // no wrapping group at all (matching the PRD mockup's own "no
        // heading above Inicio/Usuarios" shape).
        'dashboard' => [
            'group' => null,
            'cluster' => null,
            'label' => 'navigation.items.dashboard',
            'icon' => 'home',
            'route' => 'dashboard',
            'current_when' => 'dashboard',
            'permissions' => [],             // ungated -- see the empty-permissions rule in sidebar-nav.blade.php
        ],
        'users' => [
            'group' => null,
            'cluster' => null,
            'label' => 'navigation.items.users',
            'icon' => 'users',
            'route' => 'users.index',
            'current_when' => 'users.*',
            'permissions' => ['users.view'],
        ],
        'roles' => [
            'group' => 'settings',
            'cluster' => null,
            'label' => 'navigation.items.roles',
            'icon' => 'shield-check',
            'route' => 'roles.index',
            'current_when' => 'roles.*',
            'permissions' => ['roles.manage'],
        ],
        // Story 0080 -- moved from the retired `taxes` group into the
        // `store_settings` cluster (D-4): Impuestos and Envíos are the same
        // *kind* of thing (store-wide configuration) and belong grouped
        // together rather than as bare `store` siblings.
        'sales_regions' => [
            'group' => null,
            'cluster' => 'store_settings',
            'label' => 'navigation.items.sales_regions',
            'icon' => 'globe-americas',
            'route' => 'sales-regions.index',
            'current_when' => 'sales-regions.*',
            'permissions' => ['sales-regions.view'],
        ],
        'product_categories' => [
            'group' => null,
            'cluster' => 'products',
            'label' => 'navigation.items.product_categories',
            'icon' => 'tag',
            'route' => 'product-categories.index',
            'current_when' => 'product-categories.*',
            'permissions' => ['products.view'],
        ],
        // Story 0027 -- 'current_when' is 'products.*', not 'products.index', so the item stays
        // highlighted on products.create and products.edit too. 'permissions' is EXACTLY the
        // ability routes/products.php's own `can:` middleware enforces on all three routes --
        // never a broader set (see this file's own header note). Story 0080 -- 'products' is
        // just another equal child of the `products` cluster it happens to share a name with,
        // never the cluster's own "home" link (Q-1, resolved (a)) -- the cluster itself carries
        // no route/current_when of its own.
        'products' => [
            'group' => null,
            'cluster' => 'products',
            'label' => 'navigation.items.products',
            'icon' => 'cube',
            'route' => 'products.index',
            'current_when' => 'products.*',
            'permissions' => ['products.view'],
        ],
        // Story 0030 -- attribute types are a product sub-resource, so this entry gates on the
        // same 'products.view' ability as 'product_categories' and 'products' above (0028's
        // ProductAttributeTypePolicy adds no new permission module).
        'product_attribute_types' => [
            'group' => null,
            'cluster' => 'products',
            'label' => 'navigation.items.product_attribute_types',
            'icon' => 'swatch',
            'route' => 'product-attribute-types.index',
            'current_when' => 'product-attribute-types.*',
            'permissions' => ['products.view'],
        ],
        // Story 0034 -- RE-TARGETED at merge time into story 0080's new nested schema
        // (0080 shipped after 0034's own branch): 'shipping' was a flat top-level group in
        // 0034's own commit, matching the now-retired 'taxes' shape; sales_regions and
        // shipping_zones are both store-wide configuration screens in the same sense
        // (D-1/D-4), so this entry nests into the SAME `store_settings` cluster as
        // sales_regions rather than keeping its own now-nonexistent flat group.
        // 'permissions' is EXACTLY the ability routes/shipping.php's own `can:` middleware
        // enforces -- never a broader set (see this file's header note).
        'shipping_zones' => [
            'group' => null,
            'cluster' => 'store_settings',
            'label' => 'navigation.items.shipping_zones',
            'icon' => 'truck',
            'route' => 'shipping.zones.index',
            'current_when' => 'shipping.zones.*',
            'permissions' => ['shipping.view'],
        ],
        // Story 0037 -- the Shipping screen (carrier cards + grouped rate table),
        // completing the hand-off routes.md's own `shipping.index` subsection
        // names ("the paired frontend story adds items.shipping_carriers ...
        // alongside items.shipping_zones in the same store_settings cluster").
        // 'current_when' is the EXACT route name, never 'shipping.*' -- that
        // wildcard would also match shipping.zones.index and wrongly highlight
        // this item while on the zones screen (and vice versa).
        'shipping_carriers' => [
            'group' => null,
            'cluster' => 'store_settings',
            'label' => 'navigation.items.shipping_carriers',
            'icon' => 'currency-euro',
            'route' => 'shipping.index',
            'current_when' => 'shipping.index',
            'permissions' => ['shipping.view'],
        ],
        // Story 0039 -- Payment methods settings screen, nested in the same `store_settings`
        // cluster as sales_regions/shipping_zones/shipping_carriers: all four are store-wide
        // configuration screens in the same sense (D-1/D-4 of story 0080). 'permissions' is
        // EXACTLY the ability routes/payment-methods.php's own `can:` middleware enforces on
        // payment-methods.index -- never a broader set (see this file's header note).
        'payment_methods' => [
            'group' => null,
            'cluster' => 'store_settings',
            'label' => 'navigation.items.payment_methods',
            'icon' => 'credit-card',
            'route' => 'payment-methods.index',
            'current_when' => 'payment-methods.*',
            'permissions' => ['payment-methods.view'],
        ],
        // Story 0069 -- Store Languages is store-wide configuration, so it nests in the same
        // `store_settings` cluster as sales_regions / shipping / payment_methods (group null, so
        // the cluster derives its own expand state; the `settings` group's `expanded_when` is left
        // alone). 'permissions' is EXACTLY the ability routes/store-languages.php's own `can:`
        // middleware enforces on store-languages.index -- never a broader set.
        'store_languages' => [
            'group' => null,
            'cluster' => 'store_settings',
            'label' => 'navigation.items.store_languages',
            'icon' => 'language',
            'route' => 'store-languages.index',
            'current_when' => 'store-languages.*',
            'permissions' => ['store-languages.view'],
        ],
        // Story 0103 -- Invoice settings sit in the same `store_settings` cluster, right after Store
        // languages. 'permissions' is EXACTLY the ability routes/invoice-settings.php's `can:` enforces.
        'invoice_settings' => [
            'group' => null,
            'cluster' => 'store_settings',
            'label' => 'navigation.items.invoice_settings',
            'icon' => 'document-text',
            'route' => 'invoice-settings.index',
            'current_when' => 'invoice-settings.*',
            'permissions' => ['invoice-settings.view'],
        ],
        // Story 0044 -- Customers is a top-level operational module like `users` (a bare item,
        // group: null, cluster: null), not store configuration and not a sub-resource of an
        // existing cluster. 'permissions' is EXACTLY the ability routes/customers.php's own
        // `can:` middleware enforces on customers.index -- never a broader set (see this file's
        // header note).
        'customers' => [
            'group' => null,
            'cluster' => null,
            'label' => 'navigation.items.customers',
            'icon' => 'user-group',
            'route' => 'customers.index',
            'current_when' => 'customers.*',
            'permissions' => ['customers.view'],
        ],
        // Story 0055 -- Orders is a top-level operational module like `users` and `customers` (a
        // bare item: group null, cluster null; the `platform` group the task file first named was
        // retired by story 0080). 'current_when' is 'orders.*' so ONE entry stays highlighted on
        // both orders.index and orders.show. 'permissions' is EXACTLY the ability both routes'
        // `can:` middleware enforces -- never a broader set (see this file's header note). The
        // detail screen's other abilities (orders.edit, orders.refund) govern individual controls
        // in the component, not access to the module.
        'orders' => [
            'group' => null,
            'cluster' => null,
            'label' => 'navigation.items.orders',
            'icon' => 'shopping-bag',
            'route' => 'orders.index',
            'current_when' => 'orders.*',
            'permissions' => ['orders.view'],
        ],
        // Story 0110 -- Billing, a bare item right after Orders (FD-1). 'current_when' is the exact
        // route name on purpose (FD-12): `invoices.*` would also match `invoices.download`, a file
        // response, not a page. 'permissions' is exactly the ability the route's `can:` enforces.
        'invoices' => [
            'group' => null,
            'cluster' => null,
            'label' => 'navigation.items.invoices',
            'icon' => 'receipt-percent',
            'route' => 'invoices.index',
            'current_when' => 'invoices.index',
            'permissions' => ['invoices.view'],
        ],
        // Story 0063 -- Blog posts, INSERTED before `blog_tags` rather than appended: declaration
        // order is render order (sidebar-nav.blade.php's groupBy()/@foreach preserve it), and the
        // posts screen is the Blog module's headline, so it renders first in the cluster. Joins the
        // SAME `blog` cluster of the `content` group story 0060 created. 'current_when' is
        // 'blog-posts.*' so the entry stays highlighted on blog-posts.create and blog-posts.edit
        // too. 'permissions' is EXACTLY the ability routes/blog-posts.php's own `can:` middleware
        // enforces on all three routes -- never a broader set and never a related blog.* ability.
        // The icon differs from the cluster's `document-text`, from blog_tags' `hashtag` and from
        // blog_categories' `rectangle-stack`, so no two entries read as duplicates at a glance.
        'blog_posts' => [
            'group' => null,
            'cluster' => 'blog',
            'label' => 'navigation.items.blog_posts',
            'icon' => 'pencil-square',
            'route' => 'blog-posts.index',
            'current_when' => 'blog-posts.*',
            'permissions' => ['blog.view'],
        ],
        // Story 0060 -- Blog tags, nested in the `blog` cluster of the `content` group (D-4).
        // 'permissions' is EXACTLY the ability routes/blog-tags.php's own `can:` middleware
        // enforces -- never a broader set, and never a related blog.* ability (see this file's
        // header note).
        'blog_tags' => [
            'group' => null,
            'cluster' => 'blog',
            'label' => 'navigation.items.blog_tags',
            'icon' => 'hashtag',
            'route' => 'blog-tags.index',
            'current_when' => 'blog-tags.*',
            'permissions' => ['blog.view'],
        ],
        // Story 0062 -- Blog categories, appended to the SAME `blog` cluster of the `content` group
        // story 0060 created: no group and no cluster is declared here. 'permissions' is EXACTLY
        // the ability routes/blog-categories.php's own `can:` middleware enforces. The icon differs
        // visibly from blog_tags' `hashtag`, so two siblings in one cluster do not read as
        // duplicates at a glance.
        'blog_categories' => [
            'group' => null,
            'cluster' => 'blog',
            'label' => 'navigation.items.blog_categories',
            'icon' => 'rectangle-stack',
            'route' => 'blog-categories.index',
            'current_when' => 'blog-categories.*',
            'permissions' => ['blog.view'],
        ],
    ],
];
