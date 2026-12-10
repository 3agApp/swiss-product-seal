<?php

use App\Enums\OrganizationDocumentType;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationStatus;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\ApplicationDocumentsRelationManager;
use App\Filament\Resources\Organizations\RelationManagers\DeclarationsRelationManager;
use App\Models\Organization;
use App\Models\OrganizationDeclaration;
use App\Models\OrganizationDocument;
use App\Models\User;
use App\Notifications\Organizations\OrganizationApplicationRejected;
use App\Notifications\Organizations\OrganizationApproved;
use App\Notifications\Organizations\OrganizationDocumentsRequested;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake(OrganizationDocument::DISK);
    Notification::fake();
    config(['admin.email' => 'admin@example.com']);

    $this->actingAs(User::factory()->create(['email' => 'admin@example.com']));
});

/**
 * A distributor waiting on review, with an owner and a plain member.
 *
 * @return array{0: Organization, 1: User, 2: User}
 */
function waitingApplication(): array
{
    [$owner, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->submitted()->raw());

    $member = User::factory()->withoutOrganization()->create();
    $organization->members()->attach($member, ['role' => OrganizationRole::Member->value]);

    return [$organization, $owner, $member];
}

test('the list opens on the applications awaiting review', function () {
    [$waiting] = waitingApplication();
    $approved = Organization::factory()->create();

    Livewire::test(ListOrganizations::class)
        ->set('activeTab', 'review')
        ->assertCanSeeTableRecords([$waiting])
        ->assertCanNotSeeTableRecords([$approved]);
});

test('approving lets the distributor in and tells its managers only', function () {
    [$organization, $owner, $member] = waitingApplication();

    Livewire::test(ViewOrganization::class, ['record' => $organization->getRouteKey()])
        ->callAction('approve')
        ->assertHasNoActionErrors();

    expect($organization->fresh())
        ->status->toBe(OrganizationStatus::Approved)
        ->reviewed_at->not->toBeNull();

    Notification::assertSentTo($owner, OrganizationApproved::class);
    Notification::assertNotSentTo($member, OrganizationApproved::class);
});

test('asking for documents hands the application back with the message', function () {
    [$organization, $owner] = waitingApplication();

    Livewire::test(ViewOrganization::class, ['record' => $organization->getRouteKey()])
        ->callAction('requestDocuments', data: [
            'types' => [OrganizationDocumentType::VatCertificate->value],
            'message' => 'Please add your VAT certificate.',
        ])
        ->assertHasNoActionErrors();

    $organization->refresh();

    expect($organization->status)->toBe(OrganizationStatus::DocumentsRequested)
        ->and($organization->openDocumentRequest)
        ->message->toBe('Please add your VAT certificate.')
        ->and($organization->openDocumentRequest->requested_types->all())->toBe([OrganizationDocumentType::VatCertificate]);

    Notification::assertSentTo(
        $owner,
        OrganizationDocumentsRequested::class,
        fn (OrganizationDocumentsRequested $notification) => $notification->message === 'Please add your VAT certificate.',
    );
});

test('asking for documents needs a message', function () {
    [$organization] = waitingApplication();

    Livewire::test(ViewOrganization::class, ['record' => $organization->getRouteKey()])
        ->callAction('requestDocuments', data: ['message' => ''])
        ->assertHasActionErrors(['message' => 'required']);

    expect($organization->fresh()->status)->toBe(OrganizationStatus::Submitted);
});

test('rejecting records the reason and tells the managers', function () {
    [$organization, $owner] = waitingApplication();

    Livewire::test(ViewOrganization::class, ['record' => $organization->getRouteKey()])
        ->callAction('reject', data: ['reason' => 'The company is not registered.'])
        ->assertHasNoActionErrors();

    expect($organization->fresh())
        ->status->toBe(OrganizationStatus::Rejected)
        ->rejection_reason->toBe('The company is not registered.');

    Notification::assertSentTo($owner, OrganizationApplicationRejected::class);
});

test('the review actions are only offered while there is something to decide', function () {
    $draft = Organization::factory()->draft()->create();
    $approved = Organization::factory()->create();
    $supplier = Organization::factory()->supplier()->create();

    foreach ([$draft, $approved, $supplier] as $organization) {
        Livewire::test(ViewOrganization::class, ['record' => $organization->getRouteKey()])
            ->assertActionHidden('approve')
            ->assertActionHidden('requestDocuments')
            ->assertActionHidden('reject');
    }
});

test('the reviewer downloads the application papers and the signed declaration', function () {
    [$organization] = waitingApplication();
    $document = OrganizationDocument::factory()->create(['organization_id' => $organization->id, 'name' => 'extract.pdf']);
    Storage::disk(OrganizationDocument::DISK)->put($document->path, 'pdf');
    $declaration = OrganizationDeclaration::factory()->create([
        'organization_id' => $organization->id,
        'pdf_path' => OrganizationDocument::directoryFor($organization).'/declaration.pdf',
    ]);
    Storage::disk(OrganizationDocument::DISK)->put($declaration->pdf_path, 'pdf');

    Livewire::test(ApplicationDocumentsRelationManager::class, ['ownerRecord' => $organization, 'pageClass' => ViewOrganization::class])
        ->assertCanSeeTableRecords([$document])
        ->callAction(TestAction::make('download')->table($document))
        ->assertFileDownloaded('extract.pdf');

    Livewire::test(DeclarationsRelationManager::class, ['ownerRecord' => $organization, 'pageClass' => ViewOrganization::class])
        ->assertCanSeeTableRecords([$declaration])
        ->callAction(TestAction::make('download')->table($declaration))
        ->assertFileDownloaded("declaration-{$declaration->id}.pdf");
});

test('the admin can open an applicant page', function () {
    [$organization] = waitingApplication();

    $this->get(route('filament.admin.resources.organizations.view', ['record' => $organization]))->assertOk();
});
