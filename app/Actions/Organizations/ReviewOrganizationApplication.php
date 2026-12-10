<?php

namespace App\Actions\Organizations;

use App\Enums\OrganizationDocumentType;
use App\Enums\OrganizationPermission;
use App\Enums\OrganizationStatus;
use App\Models\Organization;
use App\Models\OrganizationDeclaration;
use App\Models\OrganizationDocument;
use App\Models\User;
use App\Notifications\Organizations\OrganizationApplicationRejected;
use App\Notifications\Organizations\OrganizationApplicationSubmitted;
use App\Notifications\Organizations\OrganizationApproved;
use App\Notifications\Organizations\OrganizationDocumentsRequested;
use App\Support\DistributorDeclaration;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The moves a distributor's application makes between being sent and being
 * decided.
 *
 * Each move writes the status together with whatever it leaves behind -- a
 * signed declaration, a request for documents, a reason -- and then tells
 * the side whose turn it now is. Who may make a move is decided before
 * reaching here: the applicant's managers submit, the platform admin
 * decides.
 */
class ReviewOrganizationApplication
{
    /**
     * Send the application, signed.
     *
     * The declaration is written as a PDF of exactly what was shown, in the
     * language the applicant read it in, so the record does not depend on
     * the wording files staying where they are.
     *
     * @param  array{signer_name: string, signer_role: string, ip_address: string|null, user_agent: string|null}  $signature
     */
    public function submit(Organization $organization, User $applicant, array $signature): OrganizationDeclaration
    {
        $isResubmission = $organization->status === OrganizationStatus::DocumentsRequested;

        $declaration = DB::transaction(function () use ($organization, $applicant, $signature) {
            $declaration = $organization->declarations()->create([
                'user_id' => $applicant->id,
                'contract_version' => DistributorDeclaration::currentVersion(),
                'signer_name' => $signature['signer_name'],
                'signer_role' => $signature['signer_role'],
                'ip_address' => $signature['ip_address'],
                'user_agent' => $signature['user_agent'] !== null ? Str::limit($signature['user_agent'], 1000, '') : null,
                'accepted_at' => now(),
            ]);

            $organization->openDocumentRequest?->forceFill(['fulfilled_at' => now()])->save();

            $organization->forceFill([
                'status' => OrganizationStatus::Submitted,
                'submitted_at' => now(),
                'rejection_reason' => null,
            ])->save();

            $declaration->forceFill(['pdf_path' => $this->storeDeclarationPdf($organization, $declaration)])->save();

            return $declaration;
        });

        $adminEmail = config('admin.email');

        if (filled($adminEmail)) {
            Notification::route('mail', $adminEmail)
                ->notify(new OrganizationApplicationSubmitted($organization, $applicant->name, $isResubmission));
        }

        return $declaration;
    }

    /**
     * Let the organization in.
     */
    public function approve(Organization $organization): void
    {
        $organization->forceFill([
            'status' => OrganizationStatus::Approved,
            'reviewed_at' => now(),
            'rejection_reason' => null,
        ])->save();

        Notification::send($this->managersOf($organization), new OrganizationApproved($organization));
    }

    /**
     * Hand the application back, asking for more before deciding.
     *
     * @param  list<OrganizationDocumentType>  $types
     */
    public function requestDocuments(Organization $organization, string $message, array $types = []): void
    {
        DB::transaction(function () use ($organization, $message, $types) {
            $organization->documentRequests()
                ->whereNull('fulfilled_at')
                ->update(['fulfilled_at' => now()]);

            $organization->documentRequests()->create([
                'message' => $message,
                'requested_types' => $types,
            ]);

            $organization->forceFill([
                'status' => OrganizationStatus::DocumentsRequested,
                'reviewed_at' => now(),
            ])->save();
        });

        Notification::send($this->managersOf($organization), new OrganizationDocumentsRequested($organization, $message, $types));
    }

    /**
     * Turn the application down, saying why.
     */
    public function reject(Organization $organization, string $reason): void
    {
        $organization->forceFill([
            'status' => OrganizationStatus::Rejected,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
        ])->save();

        Notification::send($this->managersOf($organization), new OrganizationApplicationRejected($organization, $reason));
    }

    /**
     * Get the members who look after the application: those who may change
     * the organization.
     *
     * @return Collection<int, User>
     */
    protected function managersOf(Organization $organization): Collection
    {
        return $organization->members()
            ->get()
            ->filter(fn (User $member): bool => $member->hasOrganizationPermission($organization, OrganizationPermission::UpdateOrganization))
            ->values();
    }

    /**
     * Print the signed declaration and file it beside the application's
     * documents.
     */
    protected function storeDeclarationPdf(Organization $organization, OrganizationDeclaration $declaration): string
    {
        $pdf = Pdf::loadView('organizations.declaration', [
            'organization' => $organization,
            'declaration' => $declaration,
            'wording' => DistributorDeclaration::html($declaration->contract_version),
        ])->setPaper('a4');

        $path = OrganizationDocument::directoryFor($organization)."/declaration-{$declaration->id}.pdf";

        Storage::disk(OrganizationDocument::DISK)->put($path, $pdf->output());

        return $path;
    }
}
