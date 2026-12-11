<?php

use App\Models\DocumentUpload;
use App\Models\OrganizationInvitation;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    OrganizationInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired organization invitations');

Schedule::call(function () {
    DocumentUpload::query()->spent()->delete();
})->daily()->description('Delete used and expired MCP upload links');
