# Directory Structure — app/Actions/ — domain actions per area

> Part of [Directory Structure](../directory-structure.md). **Read this part when:** you add or place an action class: which `app/Actions/<Area>/` folder it belongs to, and what each area's actions authorize. The other parts are listed in the [hub](../directory-structure.md#table-of-contents).

### `app/Actions/` — domain actions per area

```
app/
  Actions/NormalizeForSearch.php  The one class directly under Actions/, no subfolder (story 0022) —
                       a shared search-term normalizer belonging to no single domain; the "or
                       directly under app/Actions/ if it belongs to none" branch of the rule below,
                       with its first real occupant
  Actions/Auth/        Cross-cutting auth-state actions (EnsureRecentPasswordConfirmation — the
                       step-up freshness guard; LogRefusedPrivilegedAttempt — the refusal audit
                       line; not an area, and not Fortify's)
  Actions/Customers/   Domain actions for the Customers area (CreateCustomer, UpdateCustomer —
                       story 0041; both self-authorize their own operation as their own first
                       statement from Phase 1, matching SalesRegions/ProductCategories' shape
                       rather than ProductCategories' own initial no-caller gap, since this
                       story's own D-12 wrote the self-authorizing requirement into its task file
                       before implementation began; NotifyCustomerCreated — story 0043, the
                       recipient-resolution + dispatch action CreateCustomer calls after a
                       successful create, authorizing NOTHING of its own -- the codebase's next
                       confirmed instance of "a collaborator invoked only by an already-authorized
                       action needs no gate", after SyncProductGallery/SyncProductSalesRegions/
                       SyncProductAttributeValues/EnforceGrantorPermissionScope)
  Actions/Dashboard/   Read-side area for the dashboard home overview (story 0082), the first
                       cross-module action folder: GetDashboardCounters, GetLatestBlogPosts,
                       GetLowStockProducts, GetLatestOrders, GetSalesSeries, GetOrdersSeries.
                       Read-only, return scalars (never models); each widget is gated by its own
                       action while the dashboard route stays ungated (contract table in
                       docs/api/dashboard.md). ResolveSalesBuckets is a NON-ACTION collaborator:
                       it authorizes nothing and only four actions may call it, the two series actions and the two customer-report actions of story 0111 (pinned
                       by a test), the same "collaborator of an already-authorized action" shape
                       as CalculateTaxAmount
  Actions/Fortify/    Fortify contract implementations (CreatesNewUsers, ResetsUserPasswords)
  Actions/Invoices/    Domain actions for the Invoicing area (story 0100): SaveInvoiceSettings --
                       the only writer of `invoice_settings`; self-authorizes `update` on
                       InvoiceSetting::class through LogRefusedPrivilegedAttempt as its first
                       statement, validates through InvoiceSettingValidationRules, then writes
                       under a FOR UPDATE lock -- and ComposeInvoiceNumber, a pure
                       (series, settings, moment, counter) -> string composer that authorizes
                       nothing and never reads now() or the database (see
                       database/schema-other/invoice-settings.md). Story 0101a added three
                       more (database/schema-other/invoice-sequences.md): AllocateInvoiceNumber,
                       a NON-ACTION collaborator that authorizes nothing and is STATEFUL per
                       transaction (it caches the rows lock() locked, keyed by the current
                       DatabaseTransactionRecord; lock() and __invoke() must run at the same
                       DB::transaction nesting level; outside a transaction, without a
                       transaction record, or for a series that was not locked it throws
                       LogicException); PeekNextInvoiceNumber, a logged `viewAny` read-only
                       preview that takes a RAW partial candidate array (never a model) and
                       validates field rules only, no cross-field rules, before any model is
                       built; and SetInvoiceSequenceStart, a logged `update` action that
                       authorizes before reading any state
                       Story 0101b added the issuing family (api/invoices.md,
                       database/schema-other/invoices.md): IssueInvoice -- the ONLY entry point a
                       screen may call (logged `create` authorization on invoices plus orders.view
                       before any state read; validates the amount); IssueInvoiceForOrder -- the
                       UNGATED transaction owner, callable only by IssueInvoice, SendOrderInvoices,
                       MarkOrderAsPaid and IssueAutomaticInvoice (architecture test); and the
                       collaborators that authorize nothing: CreateStandardInvoice (transaction-bound
                       writer), ComputeOrderInvoiceBalance, SplitInvoiceAmount and BuildInvoiceLines
                       (pure), AssertInvoicesAreCurrent (out-of-date guard),
                       AssertNumberingFormatIsFree (called by SaveInvoiceSettings) and
                       ResolveInvoiceLocale (the store-language code of an invoice's text)
                       Story 0102 added the PDF family (api/invoices.md): DownloadInvoice (logged
                       `view` authorization, then the attachment), RenderInvoicePdf, BuildInvoicePdfData
                       (pure view model), LoadInvoiceLogo and FormatInvoiceMoney -- and
                       SafeBrowsershotDriver, which is NOT an action: it is a subclass of the
                       spatie/laravel-pdf BrowsershotDriver, rebound in AppServiceProvider::register()
                       to load the HTML from a private temp file (security/headless-pdf-rendering.md).
                       It sits here on purpose: it is only ever used by this area's render action, and
                       a new base folder (app/Pdf, app/Drivers) needs approval, so a single
                       package-driver subclass does not justify one. A second one is the signal to ask
  Actions/Localization/ Cross-cutting, not a module area (D24) -- the app's two default-locale
                       settings (SetDefaultUiLocale, SetDefaultNotificationLocale -- story 0068),
                       filed separately from Actions/StoreLanguages/ below even though both write
                       through one settings screen (0069), because these two classes write
                       dashboard/notification locale settings, not store-language catalog rows.
                       Named `Localization`, not `Settings`, to avoid colliding with the unrelated
                       per-user app/Livewire/Settings/ module, and matching the name story 0066
                       already chose for its own tests/Feature/Localization/ folder. Each
                       self-authorizes `update` on LocaleSetting::class as its own first statement,
                       then writes with an atomic upsert() naming only its own column (Phase 4
                       finding L1 -- see database/schema-localization.md#locale_settings)
  Actions/Media/       Domain actions for the Media Library area (StoreUploadedImage — the atomic
                       upload/convert/insert; GenerateImageConversions — the only class in the app
                       that imports the imaging library; UpdateMediaDetails — the inline
                       title/description write, and MediaPolicy::update()'s first caller)
  Actions/Orders/      Domain actions for the Orders area (CreateOrder — story 0045, the sole
                       reachable enforcement point for this story since it ships no route or
                       component: self-authorizes `create` on Order::class as its own first
                       statement, resolves every catalog row it snapshots from the database
                       rather than trusting the payload -- reading a named variant's price
                       and SKU THROUGH its own item's already-resolved product, never as an
                       independent lookup, closing a related-id-pair price-manipulation finding
                       from this story's own Phase 4 audit (see
                       docs/security/related-id-pair-resolution.md) -- and wraps the whole
                       DB::transaction() in its own retry loop rather than using `attempts:`,
                       since every row it writes is BUILT INSIDE the closure via forceCreate();
                       NotifyOrderCreated — story 0046, the recipient-resolution + dispatch
                       action CreateOrder calls after its own persistence transaction commits
                       and after order_number is finalized, authorizing NOTHING of its own --
                       the codebase's next confirmed instance of "a collaborator invoked only by
                       an already-authorized action needs no gate", after NotifyCustomerCreated
                       (0043) and SyncProductGallery/SyncProductSalesRegions/
                       SyncProductAttributeValues (Products); AddOrderItem, RemoveOrderItem,
                       UpdateOrderItemQuantity — story 0048, each self-authorizing `update` on
                       the Order via LogRefusedPrivilegedAttempt as its own first check, strictly
                       BEFORE its own state-based hard block (assertEditable(), duplicated
                       identically across all three per D-5 rather than extracted -- extract
                       once a fourth call site appears), re-verified a SECOND time inside the
                       transaction under lockForUpdate() (Phase 4 finding F-4);
                       CalculateTaxAmount — story 0053a, the ONE `subtotal × (tax_rate ÷ 100)`
                       computation (percentage, half-up) composed by RecalculateOrderTotals and
                       ResolveOrderTaxRegion so the two cannot drift;
                       RecalculateOrderTotals — the shared D-7/D-8 totals-recomputation
                       collaborator all three call from inside their own transaction, authorizing
                       NOTHING of its own for the identical already-authorized-caller reason;
                       ToNumericString and AssertWithinColumnCeiling — two pure, dependency-free,
                       never-`new`-ed collaborators (a decimal-string narrower for bcmath, and
                       the decimal(10,2) column-overflow guard) mirroring CreateOrder's own
                       private methods of the same names rather than moving or duplicating them,
                       since this story's scope fences forbid refactoring CreateOrder beyond its
                       one named trait extraction; TransitionOrderStatus — story 0049, the
                       five-step ordered action moving an order along PRD 3.2's linear ladder
                       (permission -> Cancelled guard -> same-status guard -> unconfirmed-
                       regression guard -> forceFill write), self-authorizing `transitionStatus`
                       on OrderPolicy as its own first statement with a bare Gate::authorize()
                       rather than LogRefusedPrivilegedAttempt; RecordRefund — story 0051, the
                       eleven-step refund action (permission -> validate shape -> transaction ->
                       lock order+items -> payment-state guard -> ownership guard -> over-refund
                       guard -> write refunds rows + refunded_quantity -> increment
                       refunded_amount -> derive+write payment_status -> return), gating on a
                       BARE `Gate::authorize('orders.refund')` rather than an OrderPolicy ability
                       (DR-2) -- the state-based refusal is a ValidationException raised inside
                       the action itself, never a policy method; CancelOrder — story 0050, the
                       action (permission outside the transaction -> in a transaction: locked
                       already-Cancelled and blocked-state guards -> optional stock return via
                       AdjustOrderStock, story 0091 -> forceFill status write) self-authorizing `cancel` on OrderPolicy as its
                       own first statement with a bare Gate::authorize(), NOT a call into or out
                       of TransitionOrderStatus (D-5) -- takes exactly one parameter, an Order,
                       with NO confirmation parameter (D-7, pinned by a reflection test); its
                       blocked-state guard (Order::isManuallyCancellable(), reading BOTH status
                       and payment_status) is a DIRECT THROW of OrderCancellationBlockedException
                       rather than a second Gate check, so it binds a Super Admin too -- unlike
                       an ordinary actor, whose Gate::authorize('cancel', ...) call already
                       refuses them via OrderPolicy::cancel()'s own parallel state clause before
                       this guard is ever reached, see architecture/authorization.md's Manual
                       order cancellation section)
                       ; AutoCancelFullyRefundedOrder — story 0052, the system-triggered
                       cancel a full refund causes: deliberately UNGATED (no Gate, no actor
                       read) and deliberately past both TransitionOrderStatus and CancelOrder,
                       see architecture/authorization.md
                       ; ResolveOrderTaxRegion — story 0053, resolves a physical order's tax
                       Sales Region from its OWN frozen shipping address, snapshots tax_rate and
                       derives tax_amount/total in one write. Deliberately UNGATED (D-11, callable
                       from a queued job) and deliberately NOT layered on Products\ResolveProductTaxRate
                       (D-1): that resolver answers a per-product display question, this one an
                       order's destination-based tax — two resolvers, neither calling the other
                       ; ResolveVirtualOrderSalesRegion — story 0054, the virtual-product sibling
                       of ResolveOrderTaxRegion: resolves tax from the order's OWN frozen BILLING
                       address instead of its shipping one, after a geo/fraud check comparing
                       `billing_country` against a captured `ip_derived_country` (mandatory per
                       this story's own D-9, overriding the task file's interim default) --
                       missing or mismatched IP data flags the order and resolves no tax, never
                       both (D-5). Composes the same ResolvesSalesRegionFromAddress trait as its
                       sibling and the same CalculateTaxAmount collaborator; a mixed physical/
                       virtual basket is flagged by whichever of the two actions runs (D-2, the
                       identical REASON_MIXED_BASKET token on both). Deliberately UNGATED, same
                       reasoning as ResolveOrderTaxRegion
  Actions/ProductCategories/ Domain actions for the Product Categories area (CreateProductCategory,
                       RenameProductCategory, DeleteProductCategory) — one action per operation
                       (story 0023). **Corrected — story 0025 closed the self-authorization gap this
                       line used to describe**: all three now self-authorize their own operation as
                       their own first statement through LogRefusedPrivilegedAttempt, matching every
                       other area's actions; see ProductCategoryPolicy below and
                       database/schema-products/categories-and-products.md#product_categories.
                       Story 0070 (the translatable-content mechanism, piloted here) adds two more:
                       BackfillProductCategoryTranslations — the extracted, container-resolved
                       backfill the create_product_category_translations_table migration calls,
                       split into a DB-touching `assertCanBackfill()`/`__invoke()` and a pure
                       `translationRowsFor()` transform so the part that can actually be wrong is
                       directly unit-testable; TranslateProductCategoryNameUniqueViolation — the
                       extracted MySQL-1062-vs-everything-else discriminator for the child table's
                       two UNIQUEs and two FKs, following the shipped
                       Actions/Products/TranslateProductVariantUniqueViolation precedent.
                       CreateProductCategory/RenameProductCategory now write only the category's
                       DEFAULT store-language translation through the shared
                       Actions/Translations/SetTranslation primitive (below), never a scalar column
  Actions/Blog/        Domain actions for the Blog area (CreateBlogCategory, RenameBlogCategory,
                       DeleteBlogCategory — story 0058; CreateBlogTag, RenameBlogTag,
                       SetBlogCategoryTranslation (story 0073) is the per-language name writer: self-authorizing
                       (logged `update`, first statement), self-validating (nested data against `names.{languageId}`) wrapper
                       over the unguarded Translations\SetTranslation primitive; the second of its kind after
                       ProductCategories/SetProductCategoryTranslation, and the only blog code that may import the primitive;
                       SetBlogTagTranslation (story 0075) is the tag counterpart: same shape; Blog/SetBlogPostTranslation (story 0079) is the blog post counterpart (title and body, no slug); Products/SetProductTranslation (story 0076b) is the product counterpart. Since story 0087 all five `Set*Translation` actions refuse an inactive language through `Translations/ResolveActiveStoreLanguage` (a collaborator, not an entry point: it authorizes nothing and returns the fresh active `StoreLanguage`; the action uses only that instance), enforced by `tests/Unit/ArchitectureTest.php`;
                       DeleteBlogTag, FindOrCreateBlogTag — story 0059 (story 0074: CreateBlogTag, RenameBlogTag and FindOrCreateBlogTag write the default-language `blog_tag_translations` row through SetTranslation, parent + translation in one transaction; BackfillBlogTagTranslations and TranslateBlogTagNameUniqueViolation are the migration backfill and 1062 translator); CreateBlogPost, UpdateBlogPost,
                       DeleteBlogPost (a soft delete), RestoreBlogPost, SyncBlogPostTags (the single writer of
                       blog_post_tag; authorizes nothing, its callers did) — story 0061; each other action self-authorizes as its first
                       statement through LogRefusedPrivilegedAttempt, unlike ProductCategories/
                       above). FindOrCreateBlogTag is the area's one resolve-or-create action: it validates
                       format only (an existing name is a hit, not a refusal), asks `viewAny` on its reuse
                       branch and `create` on its insert branch, and resolves a lost insert race by
                       re-fetching the winner rather than refusing. DeleteBlogTag is complete as shipped —
                       unlike DeleteBlogCategory, no later story extends it. An AREA folder, not an entity folder: one `blog.*` permission tier
                       gates categories, tags and posts alike, so the folder mirrors the gate and
                       posts actions join it rather than opening sibling folders. Story 0061
                       extended DeleteBlogCategory in place with the in-use hard block (a
                       withTrashed() count). NotifyBlogPostPublished — created as a no-op placeholder
                       by 0061 (CreateBlogPost/UpdateBlogPost call it directly, `DB::afterCommit(fn () =>
                       …)`, before its real body existed) and filled in by story 0065, keeping the same
                       `__invoke(BlogPost): void` signature every caller already matched: resolves
                       `User::permission('blog.view')->get()` (live, never cached; Super Admin excluded
                       per D-1, same reasoning as NotifyCustomerCreated/NotifyOrderCreated) and dispatches
                       `App\Notifications\BlogPostPublished` to that set. Also called from
                       App\Listeners\SendBlogPostPublishedNotification for the automatic (scheduled
                       sweep) trigger. Authorizes nothing of its own — every caller is already
                       authorized. PublishScheduledBlogPost (story 0064) is the area's ONE
                       action that does not self-authorize: system-triggered and deliberately ungated, one
                       conditional UPDATE per post, reached only from the scheduled command (see
                       architecture/authorization/domain-invariants.md#a-system-triggered-write-may-be-ungated--autocancelfullyrefundedorder-and-the-three-conditions-that-make-it-safe).
                       NotifyScheduledBlogPostPublishFailed (story 0064b) is the area's SECOND ungated
                       action, called only from the same scheduled command's own `catch` -- never
                       receives the exception, only the post's id; resolves recipients (the reachable
                       creator, else the live `blog.edit` holders) BEFORE claiming a one-day dedup
                       Cache key, and releases the key if the send throws
                       (architecture/authorization/domain-invariants.md#the-third-instance-and-the-first-collaborator-that-only-ever-reads--notifyscheduledblogpostpublishfailed)
  Actions/Products/    Domain actions for the Products area (CreateProduct, UpdateProduct,
                       DeleteProduct — each self-authorizes, unlike ProductCategories/ above;
                       SyncProductGallery — the single writer of featured_media_id and every
                       product_media row, which deliberately authorizes NOTHING because it is a
                       collaborator invoked only by the two actions that already authorized the
                       whole operation, never an independently-reachable entry point (story 0024);
                       SanitizeProductDescription — the only class in the app that imports
                       symfony/html-sanitizer, mirroring how GenerateImageConversions confines the
                       imaging library to one class; constructor-injected into CreateProduct/
                       UpdateProduct as their third collaborator, sanitizing `description` before
                       validation (story 0024a); SyncProductSalesRegions — the single writer of the
                       product_sales_region pivot, authorizing NOTHING for the identical structural
                       reason SyncProductGallery does; ResolveProductTaxRate + ResolvedTaxRate — the
                       two-tier tax-rate resolver and its answer value object; SearchSalesRegions —
                       story 0022's MultiSelectOptionsResolver implementation for the region picker
                       (story 0026); CreateProductAttributeType, UpdateProductAttributeType,
                       DeleteProductAttributeType — each self-authorizes, matching CreateProduct/
                       UpdateProduct/DeleteProduct's shape; SyncProductAttributeValues — the single
                       writer of every product_attribute_values row for a type, authorizing NOTHING
                       for the identical structural reason SyncProductGallery/SyncProductSalesRegions
                       do (story 0028); CreateProductVariant, UpdateProductVariant,
                       DeleteProductVariant — each self-authorizes `update` on the variant's PARENT
                       Product, never a ProductVariantPolicy; HashVariantCombination,
                       DeriveVariantSku, TranslateProductVariantUniqueViolation — three pure,
                       dependency-free, never-`new`-ed classes (the combination hash, the SKU
                       derivation formula plus its `checked()` validating entry point, and the
                       shared disambiguator for product_variants' two unique-index race guards)
                       filed here (alongside story 0076a's CanonicalizeProductSlug — the single slug canonicaliser shared by the actions and the ProductTranslation `saving` hook — and TranslateProductUniqueViolation, the index-name 1062 translator for sku/slug/natural-key, which since story 0076b takes an optional store-language id to re-key slug/natural-key errors to slugs.{id}/names.{id}; and SetProductTranslation, the per-language product translation writer) rather than under an unapproved app/Support/ base folder, per the
                       "or directly under app/Actions/ if it belongs to none" branch below applied
                       one level narrower — domain-scoped rather than app-wide, so app/Actions/
                       Products/ rather than app/Actions/ itself (story 0029); GenerateProductVariant
                       Combinations — the cartesian "generate all combinations" batch action (story
                       0029b), which authorizes update on the parent Product ONCE, up front for the
                       whole batch, rather than once per generated row (see
                       architecture/authorization.md), re-implements nothing (every combination is
                       created through the ordinary CreateProductVariant, never a bulk insert()), and
                       constructor-injects all FOUR of LogRefusedPrivilegedAttempt/
                       CreateProductVariant/HashVariantCombination/DeriveVariantSku — the
                       code-style.md constructor-injection exception's next confirming instance after
                       CreateProductVariant's own four-collaborator shape, two of the four again pure
                       and dependency-free, with nothing new to decide there
  Actions/Roles/       Domain actions for the Roles area (EnforceAdministratorPermissionGrant,
                       EnforceGrantorPermissionScope — both pure transformers over a save payload)
  Actions/SalesRegions/ Domain actions for the Sales Regions area (UpdateSalesRegion,
                       SetDefaultSalesRegion, SetSalesRegionActive — each the single named writer
                       of the columns it owns; all three authorize their own operation)
  Actions/Shipping/    Domain actions for the Shipping area (CreateShippingZone,
                       RenameShippingZone, DeleteShippingZone, SyncShippingZoneGeography,
                       SearchGeographyEntries — story 0033; ToggleShippingCarrier — story 0035,
                       the single named writer of `shipping_carriers.is_active`, taking the
                       DESIRED state and re-reading its row under `lockForUpdate()` inside its
                       own transaction rather than trusting a caller-supplied instance;
                       CreateShippingRate, UpdateShippingRate, DeleteShippingRate — story 0036,
                       each self-authorizing against ShippingRatePolicy as its own first
                       statement, since this story ships no route or component and the action
                       is the only reachable enforcement point; ResolveApplicableShippingRate +
                       ShippingRateResolution — the ancestry-walk rate-precedence resolver and
                       its never-bare-null result object (see architecture/shipping.md);
                       ListShippingRatesByCarrier — the grouped-by-carrier query, deliberately
                       gating nothing of its own, 0037's gating consumer)
  Actions/StoreLanguages/ Domain actions for the Store Languages catalog (AddStoreLanguage -- a
                       find-or-create, never a plain insert: reactivates an inactive row matching
                       the submitted code rather than duplicating it; RemoveStoreLanguage -- means
                       `is_active = false`, never a delete of any kind; SetDefaultStoreLanguage --
                       the single named writer of `store_languages.is_default` -- story 0068). Each
                       self-authorizes its own operation as its own first statement, matching
                       SalesRegions/'s shape; RemoveStoreLanguage and SetDefaultStoreLanguage each
                       lock the target plus every other row their invariant depends on in ONE
                       primary-key-ordered query, the same combined-lock shape SetDefaultSalesRegion
                       established
  Actions/Translations/ Cross-cutting, not a module area (story 0070, third folder in this bucket
                       alongside Actions/Auth/ and Actions/Localization/) -- the per-store-language
                       content mechanism every translatable entity's actions reuse:
                       SetTranslation -- the single write primitive, an updateOrCreate-shaped write
                       on the (entity, language) natural key via the consuming model's
                       firstTranslationOrNew() (App\Concerns\Translatable), so re-translating
                       replaces rather than duplicates a row. Deliberately authorizes and validates
                       NOTHING: the correct ability is a property of the CALLING action
                       (CreateProductCategory needs products.create, RenameProductCategory needs
                       products.edit; both call this same primitive, so a self-authorizing check
                       here would wrongly force create behind the edit permission);
                       CompareTranslatedNames -- the shared collation-aware sort comparator every
                       screen that lists a translatable entity's resolved name reuses, replacing a
                       naive `<=>` byte comparison that stopped matching the old orderBy('name')
                       column's utf8mb4_unicode_ci collation. Reuses the already-shared
                       NormalizeForSearch fold rather than introducing PHP's intl Collator
  Actions/Users/       Domain actions for the Users area (RequestEmailChange, ConfirmEmailChange,
                       CreateUser, UpdateUser — the last two authorize their own operation)
  Actions/PaymentMethods/ Domain actions for the Payment Methods area (UpdatePaymentMethodIban —
                       story 0038, the single writer of `payment_methods.iban`; self-authorizes
                       `update` as its own first statement, corrected during this story's own
                       Phase 4 security audit after shipping ungated on a since-disproven premise
                       — see database/schema-other.md#payment_methods)
```

_Last updated: 2026-11-19 — Story 0102: the `Actions/Invoices/` entry lists the PDF family and records why the `SafeBrowsershotDriver` package-driver subclass lives there. Earlier entries (0100, 0101a, 0101b) unchanged._
