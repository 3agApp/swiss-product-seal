<?php

namespace App\Ai;

use App\Enums\AiProvider;
use Closure;
use Laravel\Ai\Files\Base64Document;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Files\ProviderDocument;
use Laravel\Ai\Files\ProviderImage;
use Throwable;

/**
 * Hand a run's papers to the provider's own file store for the length of one
 * call, and take them back afterwards.
 *
 * For a provider that does not take uploads the papers go along inside the
 * request, exactly as they were given.
 */
class ProviderFiles
{
    /**
     * Where Gemini serves an uploaded file from.
     *
     * Gemini reads a file only by its full address, while the SDK hands back
     * just its name ("files/abc123") and passes that on as it is, which
     * Gemini refuses. Deleting, on the other hand, wants the name.
     */
    public const string GEMINI_FILES_URL = 'https://generativelanguage.googleapis.com/v1beta/';

    /**
     * Run the callback with the attachments it should send.
     *
     * Uploaded copies are deleted whatever happens: they are the
     * organization's papers, sitting in its own account, and nothing reads
     * them after this call. A delete that fails is reported rather than
     * thrown, so it never costs the run its answer; the provider drops
     * uploads by itself after two days anyway.
     *
     * @param  array<int, Base64Document|Base64Image>  $attachments
     * @param  Closure(array<int, Document|Image>): mixed  $callback
     */
    public function using(AiProvider $provider, string $providerName, array $attachments, Closure $callback): mixed
    {
        if (! $provider->uploadsAttachments() || $attachments === []) {
            return $callback($attachments);
        }

        $uploaded = [];

        try {
            $references = [];

            foreach ($attachments as $attachment) {
                $id = $attachment->put(provider: $providerName)->id;
                $uploaded[] = $id;

                $references[] = $attachment instanceof Base64Image
                    ? (new ProviderImage(self::GEMINI_FILES_URL.$id))->as($attachment->name())
                    : (new ProviderDocument(self::GEMINI_FILES_URL.$id))->as($attachment->name());
            }

            return $callback($references);
        } finally {
            foreach ($uploaded as $id) {
                try {
                    Document::fromId($id)->delete(provider: $providerName);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }
    }
}
