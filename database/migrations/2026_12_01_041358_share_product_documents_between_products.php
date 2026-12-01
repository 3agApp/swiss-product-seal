<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A paper can now be filed against several versions of a product at
     * once: one declaration of conformity covering the 2024 and the 2025
     * Tigerbox is one file, replaced once when it is renewed. Which
     * products a paper belongs to is read from the links from here on.
     *
     * The column on the paper stays, as the product it was first filed
     * against, and lets go of it rather than going with it: a version taken
     * away must not take a paper the other versions still rely on.
     *
     * An AI reading of a shared paper is asked for from one version and
     * reads the paper against that version's details, so it remembers which.
     */
    public function up(): void
    {
        Schema::create('product_document_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_document_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['product_id', 'product_document_id']);
            $table->index(['product_document_id', 'product_id']);
        });

        DB::table('product_document_links')->insertUsing(
            ['product_id', 'product_document_id', 'created_at', 'updated_at'],
            DB::table('product_documents')->select(['product_id', 'id', 'created_at', 'updated_at']),
        );

        Schema::table('product_documents', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('product_documents', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->change();
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
        });

        Schema::table('product_document_analyses', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->after('product_document_id')->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     *
     * A paper that lost the product it was first filed against goes back to
     * the first version still holding it, so the rollback keeps every paper
     * somebody can still reach. Its file stays where it is: the row records
     * the path, whichever product it now belongs to.
     *
     * A row linked to nothing has no product to go back to, and the column
     * may not be empty, so only that row goes -- with its file, which
     * nothing could have reached either.
     */
    public function down(): void
    {
        Schema::table('product_document_analyses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_id');
        });

        DB::table('product_documents')->whereNull('product_id')->update([
            'product_id' => DB::raw('(select product_document_links.product_id from product_document_links where product_document_links.product_document_id = product_documents.id order by product_document_links.id limit 1)'),
        ]);

        $unreachable = DB::table('product_documents')->whereNull('product_id');

        Storage::disk('local')->delete($unreachable->pluck('path')->all());
        $unreachable->delete();

        Schema::table('product_documents', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('product_documents', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable(false)->change();
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::dropIfExists('product_document_links');
    }
};
