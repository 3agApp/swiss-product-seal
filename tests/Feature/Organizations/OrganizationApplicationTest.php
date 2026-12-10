<?php

use App\Enums\OrganizationDocumentType;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Models\Organization;
use App\Models\OrganizationDocument;
use App\Models\OrganizationDocumentRequest;
use App\Models\User;
use App\Notifications\Organizations\OrganizationApplicationSubmitted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake(OrganizationDocument::DISK);
    Notification::fake();
    config(['admin.email' => 'admin@example.com']);
});

/**
 * A draft distributor with every detail filled in and the required papers
 * filed, ready to be signed and sent.
 *
 * @return array{0: User, 1: Organization}
 */
function completeApplication(): array
{
    [$user, $organization] = newOrganizationMember(organizationAttributes: [
        ...Organization::factory()->withApplication()->raw(),
        'status' => OrganizationStatus::Draft,
    ]);

    foreach ([OrganizationDocumentType::CommercialRegisterExtract, OrganizationDocumentType::SignatoryId] as $type) {
        OrganizationDocument::factory()->ofType($type)->create(['organization_id' => $organization->id]);
    }

    return [$user, $organization];
}

/**
 * The signature fields a complete submission sends.
 *
 * @return array<string, mixed>
 */
function signature(): array
{
    return [
        'declaration_accepted' => '1',
        'signer_name' => 'Anna Muster',
        'signer_role' => 'Managing director',
    ];
}

describe('creating an organization', function () {
    test('a new distributor starts as a draft and is sent to its application', function () {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('organizations.store'), ['name' => 'Acme Import', 'type' => 'distributor'])
            ->assertRedirect(route('organizations.application.show', ['organization' => 'acme-import']));

        expect(Organization::where('name', 'Acme Import')->sole()->status)->toBe(OrganizationStatus::Draft);
    });

    test('a new supplier is approved straight away', function () {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('organizations.store'), ['name' => 'Acme Factory', 'type' => 'supplier'])
            ->assertRedirect(route('organizations.edit', ['organization' => 'acme-factory']));

        expect(Organization::where('name', 'Acme Factory')->sole()->status)->toBe(OrganizationStatus::Approved);
    });

    test('a supplier created by claiming an invitation is approved', function () {
        $recipient = User::factory()->withoutOrganization()->create();
        $connection = newSupplierConnection(Organization::factory()->create(), attributes: ['contact_email' => $recipient->email]);

        $this->actingAs($recipient)
            ->post(route('connections.store', ['connection' => $connection->code]), ['mode' => 'create', 'name' => 'Claimed Factory'])
            ->assertSessionHasNoErrors();

        expect(Organization::where('name', 'Claimed Factory')->sole())
            ->type->toBe(OrganizationType::Supplier)
            ->status->toBe(OrganizationStatus::Approved);
    });
});

describe('gating', function () {
    test('a distributor waiting on its application is sent to it from its workspace', function (string $factoryState) {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->{$factoryState}()->raw());

        $this->actingAs($user)
            ->get(route('dashboard', ['current_organization' => $organization->slug]))
            ->assertRedirect(route('organizations.application.show', ['organization' => $organization->slug]));

        $this->actingAs($user)
            ->get(route('products.index', ['current_organization' => $organization->slug]))
            ->assertRedirect(route('organizations.application.show', ['organization' => $organization->slug]));
    })->with(['draft', 'submitted', 'documentsRequested', 'rejected']);

    test('a plain member of a waiting distributor is told it is not open yet', function () {
        [$user, $organization] = newOrganizationMember(OrganizationRole::Member, Organization::factory()->submitted()->raw());

        $this->actingAs($user)
            ->get(route('dashboard', ['current_organization' => $organization->slug]))
            ->assertForbidden();
    });

    test('an approved distributor reaches its workspace', function () {
        [$user, $organization] = newOrganizationMember();

        $this->actingAs($user)
            ->get(route('dashboard', ['current_organization' => $organization->slug]))
            ->assertOk();
    });

    test('a supplier has no application to open', function () {
        [$user, $organization] = newSupplierMember();

        $this->actingAs($user)
            ->get(route('organizations.application.show', $organization))
            ->assertForbidden();
    });

    test('a plain member cannot open the application', function () {
        [$user, $organization] = newOrganizationMember(OrganizationRole::Member, Organization::factory()->draft()->raw());

        $this->actingAs($user)
            ->get(route('organizations.application.show', $organization))
            ->assertForbidden();
    });
});

describe('the application page', function () {
    test('it lists what is still missing', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());

        $this->actingAs($user)
            ->get(route('organizations.application.show', $organization))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('organizations/application')
                ->where('organization.status', 'draft')
                ->where('canEdit', true)
                ->where('missingDetails', fn ($missing) => collect($missing)->contains('legal_name') && collect($missing)->contains('registration_number'))
                ->where('missingDocuments', [
                    OrganizationDocumentType::CommercialRegisterExtract->value,
                    OrganizationDocumentType::SignatoryId->value,
                ])
                ->has('declaration.html'));
    });

    test('it shows what the reviewer asked for', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->documentsRequested()->raw());

        OrganizationDocumentRequest::factory()->create([
            'organization_id' => $organization->id,
            'message' => 'The extract is too old.',
            'requested_types' => [OrganizationDocumentType::VatCertificate],
        ]);

        $this->actingAs($user)
            ->get(route('organizations.application.show', $organization))
            ->assertInertia(fn (Assert $page) => $page
                ->where('openRequest.message', 'The extract is too old.')
                ->where('openRequest.requestedTypes', [OrganizationDocumentType::VatCertificate->label()])
                ->where('missingDocuments', fn ($missing) => collect($missing)->contains(OrganizationDocumentType::VatCertificate->value)));
    });
});

describe('company details', function () {
    test('they are saved as a draft, with the company number written the register way', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());

        $this->actingAs($user)
            ->patch(route('organizations.application.update', $organization), [
                'legal_name' => 'Acme Import AG',
                'legal_form' => 'ag',
                'registration_number' => 'che103107876',
                'country' => 'CH',
            ])
            ->assertRedirect(route('organizations.application.show', $organization))
            ->assertSessionHasNoErrors();

        expect($organization->fresh())
            ->legal_name->toBe('Acme Import AG')
            ->registration_number->toBe('CHE-103.107.876');
    });

    test('a Swiss company number with a wrong check digit is refused', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());

        $this->actingAs($user)
            ->patch(route('organizations.application.update', $organization), [
                'registration_number' => 'CHE-103.107.877',
                'country' => 'CH',
            ])
            ->assertSessionHasErrors('registration_number');
    });

    test('a company registered abroad may give any registration number', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());

        $this->actingAs($user)
            ->patch(route('organizations.application.update', $organization), [
                'registration_number' => 'HRB 12345',
                'country' => 'DE',
            ])
            ->assertSessionHasNoErrors();
    });

    test('they cannot be changed once the application has been sent', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->submitted()->raw());

        $this->actingAs($user)
            ->patch(route('organizations.application.update', $organization), ['legal_name' => 'Changed'])
            ->assertForbidden();
    });
});

describe('documents', function () {
    test('a paper is filed with the application and can be downloaded', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());

        $this->actingAs($user)
            ->post(route('organizations.application.documents.store', $organization), [
                'type' => OrganizationDocumentType::CommercialRegisterExtract->value,
                'file' => UploadedFile::fake()->create('extract.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect(route('organizations.application.show', $organization));

        $document = $organization->applicationDocuments()->sole();

        expect($document)
            ->type->toBe(OrganizationDocumentType::CommercialRegisterExtract)
            ->name->toBe('extract.pdf');
        Storage::disk(OrganizationDocument::DISK)->assertExists($document->path);

        $this->actingAs($user)
            ->get(route('organizations.application.documents.show', [$organization, $document]))
            ->assertOk()
            ->assertDownload('extract.pdf');
    });

    test('a paper filed while documents are requested answers the request', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->documentsRequested()->raw());
        $request = OrganizationDocumentRequest::factory()->create(['organization_id' => $organization->id]);

        $this->actingAs($user)
            ->post(route('organizations.application.documents.store', $organization), [
                'type' => OrganizationDocumentType::VatCertificate->value,
                'file' => UploadedFile::fake()->create('vat.pdf', 50, 'application/pdf'),
            ]);

        expect($organization->applicationDocuments()->sole()->document_request_id)->toBe($request->id);
    });

    test('only PDFs and photos are accepted', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());

        $this->actingAs($user)
            ->post(route('organizations.application.documents.store', $organization), [
                'type' => OrganizationDocumentType::Other->value,
                'file' => UploadedFile::fake()->create('script.exe', 10, 'application/octet-stream'),
            ])
            ->assertSessionHasErrors('file');
    });

    test('a paper is removed along with its file', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());
        $document = OrganizationDocument::factory()->create(['organization_id' => $organization->id]);
        Storage::disk(OrganizationDocument::DISK)->put($document->path, 'pdf');

        $this->actingAs($user)
            ->delete(route('organizations.application.documents.destroy', [$organization, $document]))
            ->assertRedirect();

        $this->assertModelMissing($document);
        Storage::disk(OrganizationDocument::DISK)->assertMissing($document->path);
    });

    test('another organization cannot reach a paper', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());
        $foreign = OrganizationDocument::factory()->create();

        $this->actingAs($user)
            ->get(route('organizations.application.documents.show', [$organization, $foreign]))
            ->assertNotFound();

        $this->actingAs($user)
            ->delete(route('organizations.application.documents.destroy', [$organization, $foreign]))
            ->assertNotFound();
    });
});

describe('submitting', function () {
    test('a complete application is signed, printed, sent and the admin is told', function () {
        [$user, $organization] = completeApplication();

        $this->actingAs($user)
            ->post(route('organizations.application.submit', $organization), signature())
            ->assertRedirect(route('organizations.application.show', $organization))
            ->assertSessionHasNoErrors();

        $organization->refresh();
        $declaration = $organization->latestDeclaration;

        expect($organization->status)->toBe(OrganizationStatus::Submitted)
            ->and($organization->submitted_at)->not->toBeNull()
            ->and($declaration)
            ->signer_name->toBe('Anna Muster')
            ->signer_role->toBe('Managing director')
            ->user_id->toBe($user->id)
            ->contract_version->toBe(config('contracts.distributor_declaration.version'))
            ->ip_address->toBe('127.0.0.1');

        Storage::disk(OrganizationDocument::DISK)->assertExists($declaration->pdf_path);

        Notification::assertSentOnDemand(
            OrganizationApplicationSubmitted::class,
            fn ($notification, array $channels, object $notifiable) => $notifiable->routes['mail'] === 'admin@example.com'
                && $notification->organization->is($organization),
        );

        $this->actingAs($user)
            ->get(route('organizations.application.declaration', $organization))
            ->assertOk()
            ->assertDownload();
    });

    test('an application with details missing cannot be sent', function () {
        [$user, $organization] = completeApplication();
        $organization->update(['legal_name' => null]);

        $this->actingAs($user)
            ->post(route('organizations.application.submit', $organization), signature())
            ->assertSessionHasErrors('application');

        expect($organization->fresh()->status)->toBe(OrganizationStatus::Draft);
        Notification::assertNothingSent();
    });

    test('an application with a required document missing cannot be sent', function () {
        [$user, $organization] = completeApplication();
        $organization->applicationDocuments()->where('type', OrganizationDocumentType::SignatoryId)->delete();

        $this->actingAs($user)
            ->post(route('organizations.application.submit', $organization), signature())
            ->assertSessionHasErrors('documents');
    });

    test('the declaration has to be confirmed and signed by name', function () {
        [$user, $organization] = completeApplication();

        $this->actingAs($user)
            ->post(route('organizations.application.submit', $organization), [])
            ->assertSessionHasErrors(['declaration_accepted', 'signer_name', 'signer_role']);

        expect($organization->declarations()->count())->toBe(0);
    });

    test('an application already sent cannot be sent again', function () {
        [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->submitted()->raw());

        $this->actingAs($user)
            ->post(route('organizations.application.submit', $organization), signature())
            ->assertForbidden();
    });

    test('sending again after a request for documents closes the request and keeps the first signature', function () {
        [$user, $organization] = completeApplication();
        $organization->update(['status' => OrganizationStatus::DocumentsRequested]);
        $organization->declarations()->create([
            'contract_version' => 'old',
            'signer_name' => 'Anna Muster',
            'signer_role' => 'Managing director',
            'accepted_at' => now()->subWeek(),
        ]);
        $request = OrganizationDocumentRequest::factory()->create([
            'organization_id' => $organization->id,
            'requested_types' => [OrganizationDocumentType::VatCertificate],
        ]);
        OrganizationDocument::factory()->ofType(OrganizationDocumentType::VatCertificate)->create([
            'organization_id' => $organization->id,
            'document_request_id' => $request->id,
        ]);

        $this->actingAs($user)
            ->post(route('organizations.application.submit', $organization), signature())
            ->assertSessionHasNoErrors();

        expect($organization->fresh()->status)->toBe(OrganizationStatus::Submitted)
            ->and($request->fresh()->fulfilled_at)->not->toBeNull()
            ->and($organization->declarations()->count())->toBe(2);

        Notification::assertSentOnDemand(
            OrganizationApplicationSubmitted::class,
            fn ($notification) => $notification->isResubmission,
        );
    });

    test('a requested document still missing holds the application back', function () {
        [$user, $organization] = completeApplication();
        $organization->update(['status' => OrganizationStatus::DocumentsRequested]);
        OrganizationDocumentRequest::factory()->create([
            'organization_id' => $organization->id,
            'requested_types' => [OrganizationDocumentType::VatCertificate],
        ]);

        $this->actingAs($user)
            ->post(route('organizations.application.submit', $organization), signature())
            ->assertSessionHasErrors('documents');
    });
});

test('deleting a distributor takes its application papers off the disk', function () {
    [$user, $organization] = completeApplication();
    $document = $organization->applicationDocuments()->first();
    Storage::disk(OrganizationDocument::DISK)->put($document->path, 'pdf');

    $this->actingAs($user)
        ->delete(route('organizations.destroy', $organization), ['name' => $organization->name]);

    Storage::disk(OrganizationDocument::DISK)->assertMissing($document->path);
});
