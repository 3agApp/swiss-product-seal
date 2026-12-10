<?php

namespace App\Models;

use App\Concerns\GeneratesUniqueOrganizationSlugs;
use App\Enums\Country;
use App\Enums\LegalForm;
use App\Enums\Locale;
use App\Enums\OrganizationDocumentType;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Enums\PublicProfileField;
use App\Enums\SupplierConnectionStatus;
use App\Support\OrganizationEntitlements;
use Carbon\CarbonImmutable;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection as SupportCollection;
use Laravel\Cashier\Billable;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property OrganizationType $type
 * @property OrganizationStatus $status
 * @property string|null $legal_name
 * @property LegalForm|null $legal_form
 * @property string|null $registration_number
 * @property string|null $business_description
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $rejection_reason
 * @property string|null $stripe_id
 * @property string|null $pm_type
 * @property string|null $pm_last_four
 * @property CarbonImmutable|null $trial_ends_at
 * @property bool $billing_exempt
 * @property CarbonImmutable|null $billing_grace_ends_at
 * @property Locale $locale
 * @property string|null $logo_path
 * @property string|null $street
 * @property string|null $address_line_2
 * @property string|null $postal_code
 * @property string|null $city
 * @property Country|null $country
 * @property string|null $map_url
 * @property string|null $represented_by
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $website
 * @property string|null $vat_number
 * @property SupportCollection<int, Country>|null $production_countries
 * @property SupportCollection<int, PublicProfileField>|null $hidden_public_fields
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, OrganizationInvitation> $invitations
 * @property-read Collection<int, Membership> $memberships
 * @property-read Collection<int, Product> $products
 * @property-read ImportSource|null $importSource
 * @property-read Collection<int, ImportRun> $importRuns
 * @property-read Collection<int, ProductCategory> $productCategories
 * @property-read Collection<int, Brand> $brands
 * @property-read Collection<int, Brand> $suppliedBrands
 * @property-read Collection<int, User> $members
 * @property-read Collection<int, SupplierConnection> $supplierConnections
 * @property-read Collection<int, SupplierConnection> $distributorConnections
 * @property-read Collection<int, Product> $suppliedProducts
 * @property-read Collection<int, OrganizationDocument> $applicationDocuments
 * @property-read Collection<int, OrganizationDocumentRequest> $documentRequests
 * @property-read Collection<int, OrganizationDeclaration> $declarations
 * @property-read OrganizationDeclaration|null $latestDeclaration
 * @property-read OrganizationDocumentRequest|null $openDocumentRequest
 */
#[Fillable([
    'name', 'slug', 'type', 'status', 'locale',
    'legal_name', 'legal_form', 'registration_number', 'business_description',
    'street', 'address_line_2', 'postal_code', 'city', 'country', 'map_url',
    'represented_by', 'phone', 'email', 'website', 'vat_number', 'production_countries',
    'hidden_public_fields', 'billing_exempt', 'billing_grace_ends_at',
])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use Billable, GeneratesUniqueOrganizationSlugs, HasFactory;

    /**
     * The directory the organization's logo is kept in.
     */
    public const string LOGO_DIRECTORY = 'organization-logos';

    /**
     * The model's default values for attributes.
     *
     * Mirrors the column's default, so an organization created without a
     * language already speaks English in memory rather than only once it
     * is read back from the database.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'locale' => 'en',
        'status' => 'approved',
    ];

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Organization $organization) {
            if (empty($organization->slug)) {
                $organization->slug = static::generateUniqueOrganizationSlug($organization->name);
            }
        });

        static::updating(function (Organization $organization) {
            if ($organization->isDirty('name')) {
                $organization->slug = static::generateUniqueOrganizationSlug($organization->name, $organization->id);
            }
        });

        static::created(function (Organization $organization) {
            $organization->createDefaultProductCategories();
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => OrganizationType::class,
            'status' => OrganizationStatus::class,
            'legal_form' => LegalForm::class,
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'billing_exempt' => 'boolean',
            'billing_grace_ends_at' => 'datetime',
            'locale' => Locale::class,
            'country' => Country::class,
            'production_countries' => AsEnumCollection::of(Country::class),
            'hidden_public_fields' => AsEnumCollection::of(PublicProfileField::class),
        ];
    }

    /**
     * The directory this organization's logo is filed under.
     */
    public function logoDirectory(): string
    {
        return self::LOGO_DIRECTORY.'/'.$this->id;
    }

    /**
     * The address of the organization's logo, or null without one.
     *
     * Versioned by the last change, so a new logo is not hidden behind a
     * cached old one.
     */
    public function logoUrl(): ?string
    {
        if ($this->logo_path === null) {
            return null;
        }

        return route('organizations.logo', [
            'organization' => $this->slug,
            'v' => substr(md5($this->logo_path), 0, 8),
        ]);
    }

    /**
     * Determine if enough of an address is known to find it on a map.
     */
    public function hasAddress(): bool
    {
        return filled($this->city) && $this->country !== null;
    }

    /**
     * The countries a product supplied by this organization may come from.
     *
     * Null when the organization has not narrowed it down, which leaves
     * every country open.
     *
     * @return SupportCollection<int, Country>|null
     */
    public function allowedCountriesOfOrigin(): ?SupportCollection
    {
        if (! $this->isSupplier() || $this->production_countries === null || $this->production_countries->isEmpty()) {
            return null;
        }

        return $this->production_countries->values();
    }

    /**
     * Determine if the organization shows a detail on a product's page.
     */
    public function showsOnPublicPage(PublicProfileField $field): bool
    {
        return ! ($this->hidden_public_fields?->contains($field) ?? false);
    }

    /**
     * The company details the public may see, as shown on a product's page.
     *
     * A detail the organization has hidden reads as missing, the same as one
     * it never filled in, so the page has nothing to leak. The map link goes
     * with the address: it points at the very same place.
     *
     * @return array{name: string, logoUrl: string|null, street: string|null, addressLine2: string|null, postalCode: string|null, city: string|null, country: string|null, countryCode: string|null, mapUrl: string|null, representedBy: string|null, phone: string|null, email: string|null, website: string|null, vatNumber: string|null}
     */
    public function toPublicProfile(): array
    {
        $profile = $this->toProfile();
        $showsAddress = $this->showsOnPublicPage(PublicProfileField::Address);

        return [
            ...$profile,
            'logoUrl' => $this->showsOnPublicPage(PublicProfileField::Logo) ? $profile['logoUrl'] : null,
            'street' => $showsAddress ? $profile['street'] : null,
            'addressLine2' => $showsAddress ? $profile['addressLine2'] : null,
            'postalCode' => $showsAddress ? $profile['postalCode'] : null,
            'city' => $showsAddress ? $profile['city'] : null,
            'country' => $showsAddress ? $profile['country'] : null,
            'countryCode' => $showsAddress ? $profile['countryCode'] : null,
            'mapUrl' => $showsAddress && $this->showsOnPublicPage(PublicProfileField::MapUrl) ? $profile['mapUrl'] : null,
            'representedBy' => $this->showsOnPublicPage(PublicProfileField::RepresentedBy) ? $profile['representedBy'] : null,
            'phone' => $this->showsOnPublicPage(PublicProfileField::Phone) ? $profile['phone'] : null,
            'email' => $this->showsOnPublicPage(PublicProfileField::Email) ? $profile['email'] : null,
            'website' => $this->showsOnPublicPage(PublicProfileField::Website) ? $profile['website'] : null,
            'vatNumber' => $this->showsOnPublicPage(PublicProfileField::VatNumber) ? $profile['vatNumber'] : null,
        ];
    }

    /**
     * Every company detail, hidden or not, as its own members see it.
     *
     * @return array{name: string, logoUrl: string|null, street: string|null, addressLine2: string|null, postalCode: string|null, city: string|null, country: string|null, countryCode: string|null, mapUrl: string|null, representedBy: string|null, phone: string|null, email: string|null, website: string|null, vatNumber: string|null}
     */
    public function toProfile(): array
    {
        return [
            'name' => $this->name,
            'logoUrl' => $this->logoUrl(),
            'street' => $this->street,
            'addressLine2' => $this->address_line_2,
            'postalCode' => $this->postal_code,
            'city' => $this->city,
            'country' => $this->country?->label(),
            'countryCode' => $this->country?->value,
            'mapUrl' => $this->map_url,
            'representedBy' => $this->represented_by,
            'phone' => $this->phone,
            'email' => $this->email,
            'website' => $this->website,
            'vatNumber' => $this->vat_number,
        ];
    }

    /**
     * Determine if the organization places products on the market.
     */
    public function isDistributor(): bool
    {
        return $this->type === OrganizationType::Distributor;
    }

    /**
     * Determine if the organization supplies products to distributors.
     */
    public function isSupplier(): bool
    {
        return $this->type === OrganizationType::Supplier;
    }

    /**
     * Get what the organization's plan lets it do.
     */
    public function entitlements(): OrganizationEntitlements
    {
        return new OrganizationEntitlements($this);
    }

    /**
     * Get the name Stripe knows the customer by: the registered one.
     */
    public function stripeName(): ?string
    {
        return $this->legal_name ?? $this->name;
    }

    /**
     * Get the address Stripe sends invoices to: the company's own, or else
     * its owner's.
     */
    public function stripeEmail(): ?string
    {
        return $this->email ?? $this->owner()?->getAttribute('email');
    }

    /**
     * Get the address printed on the company's invoices.
     *
     * @return array{line1: string|null, line2: string|null, postal_code: string|null, city: string|null, country: string|null}
     */
    public function stripeAddress(): array
    {
        return [
            'line1' => $this->street,
            'line2' => $this->address_line_2,
            'postal_code' => $this->postal_code,
            'city' => $this->city,
            'country' => $this->country?->value,
        ];
    }

    /**
     * Get the languages Stripe writes to the customer in.
     *
     * @return array<int, string>
     */
    public function stripePreferredLocales(): array
    {
        return [$this->locale->value];
    }

    /**
     * Determine if the organization has been let in and may use the platform.
     */
    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    /**
     * The application details still missing before it can be sent.
     *
     * Keyed by field, so the form can mark each one. The address, contact
     * and VAT fields are the same ones the company profile edits.
     *
     * @return array<string, string>
     */
    public function missingApplicationDetails(): array
    {
        $required = [
            'legal_name' => __('legal name'),
            'legal_form' => __('legal form'),
            'registration_number' => __('company number (UID)'),
            'street' => __('street'),
            'postal_code' => __('postal code'),
            'city' => __('city'),
            'country' => __('country'),
            'represented_by' => __('authorised signatory'),
            'phone' => __('phone'),
            'email' => __('email'),
            'business_description' => __('what your company sells'),
        ];

        return collect($required)
            ->filter(fn (string $label, string $field) => blank($this->getAttribute($field)))
            ->all();
    }

    /**
     * The kinds of document the application cannot be sent without and
     * that have not been uploaded yet.
     *
     * An open request for more documents adds the kinds it named.
     *
     * @return list<OrganizationDocumentType>
     */
    public function missingApplicationDocuments(): array
    {
        $uploaded = $this->applicationDocuments()->pluck('type');

        $openRequest = $this->openDocumentRequest()->first();
        $requested = $openRequest->requested_types ?? collect();
        $answered = $openRequest?->documents()->pluck('type') ?? collect();

        return array_values(array_filter(
            OrganizationDocumentType::cases(),
            fn (OrganizationDocumentType $type): bool => ($type->isRequiredForApplication() && ! $uploaded->contains($type))
                || ($requested->contains($type) && ! $answered->contains($type)),
        ));
    }

    /**
     * Get the papers the organization filed with its application.
     *
     * @return HasMany<OrganizationDocument, $this>
     */
    public function applicationDocuments(): HasMany
    {
        return $this->hasMany(OrganizationDocument::class)->latest('id');
    }

    /**
     * Get every request the platform made for more documents, newest first.
     *
     * @return HasMany<OrganizationDocumentRequest, $this>
     */
    public function documentRequests(): HasMany
    {
        return $this->hasMany(OrganizationDocumentRequest::class)->latest('id');
    }

    /**
     * Get the request for more documents still waiting on the applicant.
     *
     * @return HasOne<OrganizationDocumentRequest, $this>
     */
    public function openDocumentRequest(): HasOne
    {
        return $this->hasOne(OrganizationDocumentRequest::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->whereNull('fulfilled_at'));
    }

    /**
     * Get every declaration the organization signed, newest first.
     *
     * @return HasMany<OrganizationDeclaration, $this>
     */
    public function declarations(): HasMany
    {
        return $this->hasMany(OrganizationDeclaration::class)->latest('id');
    }

    /**
     * Get the declaration signed most recently.
     *
     * @return HasOne<OrganizationDeclaration, $this>
     */
    public function latestDeclaration(): HasOne
    {
        return $this->hasOne(OrganizationDeclaration::class)->latestOfMany();
    }

    /**
     * Get the organization owner.
     */
    public function owner(): ?Model
    {
        return $this->members()
            ->wherePivot('role', OrganizationRole::Owner->value)
            ->first();
    }

    /**
     * The membership of the organization's owner.
     *
     * owner() answers with the user and runs a query each time. This is the
     * relation, so a listing can eager load the owner and sort or search on
     * their address without a query per row.
     *
     * @return HasOne<Membership, $this>
     */
    public function ownerMembership(): HasOne
    {
        return $this->hasOne(Membership::class)->where('role', OrganizationRole::Owner->value);
    }

    /**
     * Get all members of this organization.
     *
     * @return BelongsToMany<User, $this, Membership, 'pivot'>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_members', 'organization_id', 'user_id')
            ->using(Membership::class)
            ->withPivot(['role'])
            ->withTimestamps();
    }

    /**
     * Get all memberships for this organization.
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Get the AI provider this organization has connected.
     *
     * Absent for most organizations: the feature it powers degrades to
     * filling the fields in by hand, so having no provider is an ordinary
     * state rather than a broken one.
     *
     * @return HasOne<OrganizationAiSetting, $this>
     */
    public function aiSetting(): HasOne
    {
        return $this->hasOne(OrganizationAiSetting::class);
    }

    /**
     * Get the source the organization imports its catalogue from.
     *
     * @return HasOne<ImportSource, $this>
     */
    public function importSource(): HasOne
    {
        return $this->hasOne(ImportSource::class);
    }

    /**
     * Get the organization's imports from its source system, newest first.
     *
     * @return HasMany<ImportRun, $this>
     */
    public function importRuns(): HasMany
    {
        return $this->hasMany(ImportRun::class)->latest('id');
    }

    /**
     * Get all products for this organization.
     *
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Get the organization's own list of legal families.
     *
     * @return HasMany<ProductCategory, $this>
     */
    public function productCategories(): HasMany
    {
        return $this->hasMany(ProductCategory::class);
    }

    /**
     * Get every homework sheet the organization keeps, across all of its
     * legal families.
     *
     * A template belongs to a category rather than to an organization, so
     * reaching them all means going through the categories. The product
     * form wants the whole set in one go: it narrows the list to the chosen
     * family on the client rather than asking the server again.
     *
     * @return HasManyThrough<ProductTemplate, ProductCategory, $this>
     */
    public function productTemplates(): HasManyThrough
    {
        return $this->hasManyThrough(ProductTemplate::class, ProductCategory::class);
    }

    /**
     * Get the makers reachable from this organization as a distributor.
     *
     * A brand is named under one supplier connection, so a distributor's
     * list is everything named under the trades it holds -- including a
     * connection it has revoked, whose products stay in the catalog and
     * have to keep reading as something.
     *
     * There is no starting list to match the legal families: a family
     * comes from regulation, while the makers behind a trade are its own.
     *
     * @return HasManyThrough<Brand, SupplierConnection, $this>
     */
    public function brands(): HasManyThrough
    {
        return $this->hasManyThrough(
            Brand::class,
            SupplierConnection::class,
            'distributor_organization_id',
            'supplier_connection_id',
            'id',
            'id',
        );
    }

    /**
     * Get the makers this organization names as a supplier.
     *
     * Narrowed to live connections the way suppliedProducts is: a supplier
     * whose connection has been revoked has lost the products, and has no
     * business editing the brands filed against them either.
     *
     * @return HasManyThrough<Brand, SupplierConnection, $this>
     */
    public function suppliedBrands(): HasManyThrough
    {
        return $this->hasManyThrough(
            Brand::class,
            SupplierConnection::class,
            'supplier_organization_id',
            'supplier_connection_id',
            'id',
            'id',
        )->where('supplier_connections.status', SupplierConnectionStatus::Active->value);
    }

    /**
     * Give the organization the legal families it starts out with.
     *
     * Organizations are created from onboarding, from the organization
     * settings and from claiming a supplier invitation, so this hangs off the
     * created event rather than off any one of those paths. Only a
     * distributor files products under a category, and an organization cannot
     * change type once created, so a supplier is left without a list rather
     * than with one nothing will ever read.
     */
    public function createDefaultProductCategories(): void
    {
        if (! $this->isDistributor()) {
            return;
        }

        /**
         * The names are the organization's own data from here on, so they
         * are written in the language it speaks rather than translated on
         * the way out: renaming one is then the same for everybody.
         */
        foreach (ProductCategory::DEFAULT_NAMES as $name) {
            $this->productCategories()->create(['name' => __($name, locale: $this->locale->value)]);
        }
    }

    /**
     * Get all invitations for this organization.
     *
     * @return HasMany<OrganizationInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class);
    }

    /**
     * Get the connections where this organization is the distributor.
     *
     * @return HasMany<SupplierConnection, $this>
     */
    public function supplierConnections(): HasMany
    {
        return $this->hasMany(SupplierConnection::class, 'distributor_organization_id');
    }

    /**
     * Get the connections where this organization is the supplier.
     *
     * @return HasMany<SupplierConnection, $this>
     */
    public function distributorConnections(): HasMany
    {
        return $this->hasMany(SupplierConnection::class, 'supplier_organization_id');
    }

    /**
     * Get the products this organization supplies through active connections.
     *
     * The status filter belongs to the relationship rather than to any caller,
     * so revoking a connection takes effect at once for the product list, the
     * scoped route binding and the product policy alike.
     *
     * @return HasManyThrough<Product, SupplierConnection, $this>
     */
    public function suppliedProducts(): HasManyThrough
    {
        return $this->hasManyThrough(
            Product::class,
            SupplierConnection::class,
            'supplier_organization_id',
            'supplier_connection_id',
            'id',
            'id',
        )->where('supplier_connections.status', SupplierConnectionStatus::Active->value);
    }

    /**
     * Get the relationship used to resolve scoped child route bindings.
     *
     * Products and brands reach a supplier organization through its active
     * supplier connections instead of through ownership, so the two sides
     * of the platform resolve "/{current_organization}/products/{product}"
     * through different relationships. A miss still raises a
     * model-not-found, so an organization asking for a row it cannot see
     * gets a 404.
     *
     * @param  string  $childType
     */
    protected function childRouteBindingRelationshipName($childType): string
    {
        if ($childType === 'product' && $this->isSupplier()) {
            return 'suppliedProducts';
        }

        if ($childType === 'brand' && $this->isSupplier()) {
            return 'suppliedBrands';
        }

        return parent::childRouteBindingRelationshipName($childType);
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
