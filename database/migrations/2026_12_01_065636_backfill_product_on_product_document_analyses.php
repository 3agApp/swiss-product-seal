<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Every AI reading made before papers could be shared was made against
     * the one product its paper belonged to, and now says so. From here on
     * a reading that names no product is one whose version has since been
     * deleted, and it is shown on none of the versions left: what it found
     * was about the one that is gone.
     */
    public function up(): void
    {
        DB::table('product_document_analyses')->whereNull('product_id')->update([
            'product_id' => DB::raw('(select product_documents.product_id from product_documents where product_documents.id = product_document_analyses.product_document_id)'),
        ]);
    }

    /**
     * Reverse the migrations.
     *
     * Nothing to undo: the column goes with the sharing migration, and the
     * readings named their product correctly either way.
     */
    public function down(): void
    {
        //
    }
};
