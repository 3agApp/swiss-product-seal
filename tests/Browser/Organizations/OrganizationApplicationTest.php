<?php

use App\Enums\OrganizationDocumentType;
use App\Enums\OrganizationStatus;
use App\Models\Organization;
use App\Models\OrganizationDocument;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake(OrganizationDocument::DISK);
    Notification::fake();
});

/**
 * The papers are filed before the page opens: the browser test server does
 * not pass uploaded files on to the app, so uploading is covered by the
 * feature tests instead.
 */
test('a distributor fills in its application and signs it', function () {
    [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->draft()->raw());

    OrganizationDocument::factory()->ofType(OrganizationDocumentType::CommercialRegisterExtract)
        ->create(['organization_id' => $organization->id, 'name' => 'extract.pdf']);
    OrganizationDocument::factory()->ofType(OrganizationDocumentType::SignatoryId)
        ->create(['organization_id' => $organization->id, 'name' => 'passport.pdf']);

    $this->actingAs($user);

    $page = visit(route('organizations.application.show', $organization));

    $page->assertSee('Apply as a distributor')
        ->assertSee('Application not sent')
        ->fill('@application-legal-name', 'Acme Import AG')
        ->click('@application-legal-form')
        ->click('[role="option"]:has-text("Corporation (AG / SA)")')
        ->fill('@application-registration-number', 'che103107876')
        ->fill('@application-street', 'Tramstrasse 66')
        ->fill('@application-postal-code', '4142')
        ->fill('@application-city', 'Münchenstein')
        ->click('@application-country')
        ->fill('[cmdk-input]', 'switz')
        ->click('@country-option-CH')
        ->fill('@application-represented-by', 'Anna Muster')
        ->fill('@application-email', 'info@acme.example')
        ->fill('@application-phone', '+41 61 683 47 57')
        ->fill('@application-business-description', 'Toys imported from the EU.')
        ->click('@application-details-save')
        ->assertSee('Company details saved.')
        ->assertSee('extract.pdf')
        ->assertSee('passport.pdf')
        ->fill('@application-signer-role', 'Managing director')
        ->click('@application-declaration-accepted')
        ->click('@application-submit')
        ->assertSee('Application sent.')
        ->assertSee('Under review')
        ->assertSee('Signed by Anna Muster (Managing director)')
        ->assertNoJavaScriptErrors();

    expect($organization->fresh())
        ->status->toBe(OrganizationStatus::Submitted)
        ->registration_number->toBe('CHE-103.107.876')
        ->and($organization->applicationDocuments()->count())->toBe(2)
        ->and($organization->declarations()->sole()->signer_name)->toBe('Anna Muster');
});

test('a distributor waiting on review lands on its application instead of the dashboard', function () {
    [$user, $organization] = newOrganizationMember(organizationAttributes: Organization::factory()->submitted()->raw());

    $this->actingAs($user);

    visit(route('dashboard', ['current_organization' => $organization->slug]))
        ->assertPathIs("/settings/organizations/{$organization->slug}/application")
        ->assertSee('Under review')
        ->assertDontSee('Sign and send application')
        ->assertNoJavaScriptErrors();
});
