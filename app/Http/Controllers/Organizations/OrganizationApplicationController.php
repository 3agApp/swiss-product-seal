<?php

namespace App\Http\Controllers\Organizations;

use App\Actions\Organizations\ReviewOrganizationApplication;
use App\Enums\Country;
use App\Enums\LegalForm;
use App\Enums\OrganizationDocumentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\SaveOrganizationApplicationRequest;
use App\Http\Requests\Organizations\SaveOrganizationDocumentRequest;
use App\Http\Requests\Organizations\SubmitOrganizationApplicationRequest;
use App\Models\Organization;
use App\Models\OrganizationDeclaration;
use App\Models\OrganizationDocument;
use App\Support\DistributorDeclaration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * A distributor's application to be let onto the platform: its company
 * details, its papers, and the declaration it signs to send them.
 *
 * Reachable while the organization is still waiting, which is the point:
 * every page under the organization sends a distributor that has not been
 * approved here instead.
 */
class OrganizationApplicationController extends Controller
{
    /**
     * Show the application.
     */
    public function show(Request $request, Organization $organization): Response
    {
        Gate::authorize('viewApplication', $organization);

        $organization->loadMissing(['applicationDocuments', 'openDocumentRequest', 'latestDeclaration']);

        $openRequest = $organization->openDocumentRequest;
        $declaration = $organization->latestDeclaration;

        return Inertia::render('organizations/application', [
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'slug' => $organization->slug,
                'status' => $organization->status->value,
                'statusLabel' => $organization->status->label(),
                'statusDescription' => $organization->status->description(),
                'submittedAt' => $organization->submitted_at?->toISOString(),
                'rejectionReason' => $organization->rejection_reason,
            ],
            'details' => [
                'legal_name' => $organization->legal_name,
                'legal_form' => $organization->legal_form?->value,
                'registration_number' => $organization->registration_number,
                'vat_number' => $organization->vat_number,
                'street' => $organization->street,
                'address_line_2' => $organization->address_line_2,
                'postal_code' => $organization->postal_code,
                'city' => $organization->city,
                'country' => $organization->country?->value,
                'represented_by' => $organization->represented_by,
                'phone' => $organization->phone,
                'email' => $organization->email,
                'website' => $organization->website,
                'business_description' => $organization->business_description,
            ],
            'documents' => $organization->applicationDocuments->map(fn (OrganizationDocument $document) => [
                'id' => $document->id,
                'type' => $document->type->value,
                'typeLabel' => $document->type->label(),
                'name' => $document->name,
                'size' => $document->size,
                'uploadedAt' => $document->created_at?->toISOString(),
            ])->values(),
            'openRequest' => $openRequest === null ? null : [
                'message' => $openRequest->message,
                'requestedTypes' => ($openRequest->requested_types ?? collect())
                    ->map(fn (OrganizationDocumentType $type) => $type->label())
                    ->values(),
                'requestedAt' => $openRequest->created_at?->toISOString(),
            ],
            'missingDetails' => array_keys($organization->missingApplicationDetails()),
            'missingDocuments' => array_map(fn (OrganizationDocumentType $type) => $type->value, $organization->missingApplicationDocuments()),
            'declaration' => [
                'version' => DistributorDeclaration::currentVersion(),
                'html' => DistributorDeclaration::html(),
            ],
            'signedDeclaration' => $declaration === null ? null : [
                'signerName' => $declaration->signer_name,
                'signerRole' => $declaration->signer_role,
                'acceptedAt' => $declaration->accepted_at->toISOString(),
                'hasPdf' => $declaration->pdf_path !== null,
            ],
            'canEdit' => $request->user()->can('editApplication', $organization),
            'availableCountries' => Country::options(),
            'legalForms' => LegalForm::options(),
            'documentTypes' => OrganizationDocumentType::options(),
        ]);
    }

    /**
     * Save the company details, complete or not.
     */
    public function update(SaveOrganizationApplicationRequest $request, Organization $organization): RedirectResponse
    {
        Gate::authorize('editApplication', $organization);

        $organization->update($request->applicationAttributes());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Company details saved.')]);

        return to_route('organizations.application.show', ['organization' => $organization->slug]);
    }

    /**
     * File a paper with the application.
     *
     * Filed against the open request for more documents, when there is one,
     * so the reviewer sees what came in answer.
     */
    public function storeDocument(SaveOrganizationDocumentRequest $request, Organization $organization): RedirectResponse
    {
        Gate::authorize('editApplication', $organization);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        $path = $file->storeAs(
            OrganizationDocument::directoryFor($organization),
            Str::uuid().'.'.strtolower($file->getClientOriginalExtension() ?: $file->extension()),
            OrganizationDocument::DISK,
        );

        try {
            $organization->applicationDocuments()->create([
                'document_request_id' => $organization->openDocumentRequest?->id,
                'type' => $request->validated('type'),
                'name' => $file->getClientOriginalName(),
                'path' => $path,
                'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                'size' => $file->getSize(),
                'uploaded_by' => $request->user()->id,
            ]);
        } catch (Throwable $exception) {
            Storage::disk(OrganizationDocument::DISK)->delete((string) $path);

            throw $exception;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document uploaded.')]);

        return to_route('organizations.application.show', ['organization' => $organization->slug]);
    }

    /**
     * Download a paper filed with the application.
     */
    public function showDocument(Organization $organization, OrganizationDocument $document): StreamedResponse
    {
        Gate::authorize('viewApplication', $organization);

        abort_unless($document->organization_id === $organization->id, 404);

        return Storage::disk(OrganizationDocument::DISK)->download($document->path, $document->name);
    }

    /**
     * Take a paper back out of the application.
     */
    public function destroyDocument(Organization $organization, OrganizationDocument $document): RedirectResponse
    {
        Gate::authorize('editApplication', $organization);

        abort_unless($document->organization_id === $organization->id, 404);

        $document->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document removed.')]);

        return to_route('organizations.application.show', ['organization' => $organization->slug]);
    }

    /**
     * Sign the declaration and send the application.
     */
    public function submit(SubmitOrganizationApplicationRequest $request, Organization $organization, ReviewOrganizationApplication $review): RedirectResponse
    {
        $review->submit($organization, $request->user(), [
            'signer_name' => $request->validated('signer_name'),
            'signer_role' => $request->validated('signer_role'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Application sent. We will email you once it has been reviewed.')]);

        return to_route('organizations.application.show', ['organization' => $organization->slug]);
    }

    /**
     * Download the declaration as it was last signed.
     */
    public function declaration(Organization $organization): StreamedResponse
    {
        Gate::authorize('viewApplication', $organization);

        /** @var OrganizationDeclaration|null $declaration */
        $declaration = $organization->latestDeclaration;

        abort_if($declaration?->pdf_path === null, 404);

        return Storage::disk(OrganizationDocument::DISK)->download(
            $declaration->pdf_path,
            Str::slug($organization->name).'-declaration.pdf',
        );
    }
}
