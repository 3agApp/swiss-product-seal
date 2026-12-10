<?php

use App\Http\Controllers\Organizations\OrganizationAiSettingController;
use App\Http\Controllers\Organizations\OrganizationApplicationController;
use App\Http\Controllers\Organizations\OrganizationBillingController;
use App\Http\Controllers\Organizations\OrganizationController;
use App\Http\Controllers\Organizations\OrganizationInvitationController;
use App\Http\Controllers\Organizations\OrganizationLogoController;
use App\Http\Controllers\Organizations\OrganizationMemberController;
use App\Http\Controllers\Organizations\OrganizationProfileController;
use App\Http\Controllers\Settings\LanguageController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Middleware\EnsureOrganizationMembership;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/**
 * Signed in or not: the login page needs a language switch as much as the
 * dashboard does.
 */
Route::patch('settings/language', LanguageController::class)->name('language.update');

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    // Appearance is a section of the profile page now. The old address
    // still works for bookmarks and links in sent mail.
    Route::redirect('settings/appearance', '/settings/profile#appearance')->name('appearance.edit');

    Route::get('settings/organizations', [OrganizationController::class, 'index'])->name('organizations.index');
    Route::post('settings/organizations', [OrganizationController::class, 'store'])->name('organizations.store');

    Route::middleware(EnsureOrganizationMembership::class)->group(function () {
        Route::get('settings/organizations/{organization}', [OrganizationController::class, 'edit'])->name('organizations.edit');
        Route::patch('settings/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
        Route::patch('settings/organizations/{organization}/profile', [OrganizationProfileController::class, 'update'])->name('organizations.profile.update');
        Route::post('settings/organizations/{organization}/logo', [OrganizationLogoController::class, 'store'])->name('organizations.logo.store');
        Route::delete('settings/organizations/{organization}/logo', [OrganizationLogoController::class, 'destroy'])->name('organizations.logo.destroy');
        Route::delete('settings/organizations/{organization}', [OrganizationController::class, 'destroy'])->name('organizations.destroy');
        Route::post('settings/organizations/{organization}/switch', [OrganizationController::class, 'switch'])->name('organizations.switch');
        Route::delete('settings/organizations/{organization}/leave', [OrganizationController::class, 'leave'])->name('organizations.leave');

        /**
         * A distributor's application to be let in. Reachable while it is
         * still waiting, unlike everything under the organization itself.
         */
        Route::get('settings/organizations/{organization}/application', [OrganizationApplicationController::class, 'show'])->name('organizations.application.show');
        Route::patch('settings/organizations/{organization}/application', [OrganizationApplicationController::class, 'update'])->name('organizations.application.update');
        Route::post('settings/organizations/{organization}/application/documents', [OrganizationApplicationController::class, 'storeDocument'])->name('organizations.application.documents.store');
        Route::get('settings/organizations/{organization}/application/documents/{document}', [OrganizationApplicationController::class, 'showDocument'])->name('organizations.application.documents.show');
        Route::delete('settings/organizations/{organization}/application/documents/{document}', [OrganizationApplicationController::class, 'destroyDocument'])->name('organizations.application.documents.destroy');
        Route::post('settings/organizations/{organization}/application/submit', [OrganizationApplicationController::class, 'submit'])->name('organizations.application.submit');
        Route::get('settings/organizations/{organization}/application/declaration', [OrganizationApplicationController::class, 'declaration'])->name('organizations.application.declaration');

        Route::get('settings/organizations/{organization}/billing', [OrganizationBillingController::class, 'show'])->name('organizations.billing.show');
        Route::post('settings/organizations/{organization}/billing/checkout', [OrganizationBillingController::class, 'checkout'])->name('organizations.billing.checkout');
        Route::get('settings/organizations/{organization}/billing/portal', [OrganizationBillingController::class, 'portal'])->name('organizations.billing.portal');

        Route::patch('settings/organizations/{organization}/ai-provider', [OrganizationAiSettingController::class, 'update'])->name('organizations.ai-provider.update');
        Route::delete('settings/organizations/{organization}/ai-provider', [OrganizationAiSettingController::class, 'destroy'])->name('organizations.ai-provider.destroy');

        Route::patch('settings/organizations/{organization}/members/{user}', [OrganizationMemberController::class, 'update'])->name('organizations.members.update');
        Route::delete('settings/organizations/{organization}/members/{user}', [OrganizationMemberController::class, 'destroy'])->name('organizations.members.destroy');

        Route::post('settings/organizations/{organization}/invitations', [OrganizationInvitationController::class, 'store'])->name('organizations.invitations.store');
        Route::delete('settings/organizations/{organization}/invitations/{invitation}', [OrganizationInvitationController::class, 'destroy'])->name('organizations.invitations.destroy');
        Route::post('settings/organizations/{organization}/invitations/{invitation}/resend', [OrganizationInvitationController::class, 'resend'])
            ->middleware('throttle:6,1')
            ->name('organizations.invitations.resend');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
