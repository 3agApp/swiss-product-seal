<?php

namespace App\Ai;

use App\Models\OrganizationAiSetting;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Ai\Files\LocalDocument;
use Laravel\Ai\Files\LocalImage;
use Laravel\Ai\Files\ProviderDocument;
use Laravel\Ai\Files\ProviderImage;
use RuntimeException;
use Throwable;

/**
 * Hand a run's papers to the provider's own file store for the length of one
 * call, and take them back afterwards.
 *
 * For a provider that does not take uploads the papers go along inside the
 * request, exactly as they were given.
 *
 * Gemini's file API is called directly rather than through the SDK, whose
 * file client has no timeout, does not wait for a file to be ready, and
 * hands Gemini the file's name where it needs the file's full address.
 */
class ProviderFiles
{
    /**
     * How long uploading one run's papers, and waiting for the provider to
     * have them ready, may take altogether, in seconds -- set aside in the
     * job's timeout ahead of the answer.
     */
    public const int UPLOAD_SECONDS = 60;

    /**
     * Where Gemini takes an upload.
     */
    public const string GEMINI_UPLOAD_URL = 'https://generativelanguage.googleapis.com/upload/v1beta/files';

    /**
     * Where Gemini serves an uploaded file from, followed by its name
     * ("files/abc123"). A prompt refers to the file by this full address.
     */
    public const string GEMINI_FILES_URL = 'https://generativelanguage.googleapis.com/v1beta/';

    /**
     * How long a delete may take, in seconds. Short: nothing waits on it.
     */
    private const int DELETE_TIMEOUT_SECONDS = 10;

    /**
     * Run the callback with the attachments it should send.
     *
     * Uploaded copies are deleted whatever happens: they are the
     * organization's papers, sitting in its own account, and nothing reads
     * them after this call. A delete that fails is reported rather than
     * thrown, so it never costs the run its answer; Gemini drops uploads by
     * itself after two days anyway.
     *
     * @param  array<int, LocalDocument|LocalImage>  $attachments
     * @param  Closure(array<int, LocalDocument|LocalImage|ProviderDocument|ProviderImage>): mixed  $callback
     *
     * @throws RuntimeException when the papers could not be uploaded or made ready in time.
     */
    public function using(OrganizationAiSetting $setting, array $attachments, Closure $callback): mixed
    {
        if (! $setting->provider->uploadsAttachments() || $attachments === []) {
            return $callback($attachments);
        }

        $key = (string) $setting->api_key;
        $deadline = microtime(true) + self::UPLOAD_SECONDS;
        $uploaded = [];

        try {
            $references = [];

            foreach ($attachments as $attachment) {
                $name = $this->upload($key, $attachment, $deadline);
                $uploaded[] = $name;

                $references[] = $attachment instanceof LocalImage
                    ? (new ProviderImage(self::GEMINI_FILES_URL.$name))->as($attachment->name())
                    : (new ProviderDocument(self::GEMINI_FILES_URL.$name))->as($attachment->name());
            }

            foreach ($uploaded as $name) {
                $this->waitUntilActive($key, $name, $deadline);
            }

            return $callback($references);
        } finally {
            foreach ($uploaded as $name) {
                $this->delete($key, $name);
            }
        }
    }

    /**
     * Upload one paper, streamed from disk, and get the name Gemini gave it.
     *
     * @throws RequestException|ConnectionException|RuntimeException
     */
    private function upload(string $key, LocalDocument|LocalImage $attachment, float $deadline): string
    {
        $handle = fopen($attachment->path, 'r');

        if ($handle === false) {
            throw new RuntimeException("Could not open {$attachment->path} to upload it.");
        }

        $fileName = $attachment->name() ?? basename($attachment->path);

        try {
            $response = Http::timeout($this->secondsLeft($deadline))
                ->withHeaders(['x-goog-api-key' => $key])
                ->attach('file', $handle, $fileName, ['Content-Type' => $attachment->mimeType() ?? 'application/octet-stream'])
                ->post(self::GEMINI_UPLOAD_URL, ['file' => ['display_name' => $fileName]])
                ->throw();
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $name = $response->json('file.name');

        if (! is_string($name) || ! str_starts_with($name, 'files/')) {
            throw new RuntimeException('Gemini accepted an upload without naming it.');
        }

        return $name;
    }

    /**
     * Wait until Gemini has finished processing a file.
     *
     * A file is usable only once it is ACTIVE. A long PDF can still be
     * PROCESSING for a few seconds after its upload, and a prompt that
     * refers to it before then is refused outright.
     *
     * @throws RequestException|ConnectionException|RuntimeException
     */
    private function waitUntilActive(string $key, string $name, float $deadline): void
    {
        while (true) {
            $state = Http::timeout($this->secondsLeft($deadline))
                ->withHeaders(['x-goog-api-key' => $key])
                ->get(self::GEMINI_FILES_URL.$name)
                ->throw()
                ->json('state');

            if ($state === 'ACTIVE') {
                return;
            }

            if ($state === 'FAILED') {
                throw new RuntimeException("Gemini could not process {$name}.");
            }

            $this->secondsLeft($deadline);

            Sleep::for(1)->second();
        }
    }

    /**
     * Delete an uploaded file, reporting rather than throwing on failure.
     */
    private function delete(string $key, string $name): void
    {
        try {
            Http::timeout(self::DELETE_TIMEOUT_SECONDS)
                ->withHeaders(['x-goog-api-key' => $key])
                ->delete(self::GEMINI_FILES_URL.$name)
                ->throw();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Get how many whole seconds are left before the deadline.
     *
     * @throws RuntimeException when there are none.
     */
    private function secondsLeft(float $deadline): int
    {
        $left = (int) floor($deadline - microtime(true));

        if ($left < 1) {
            throw new RuntimeException('Uploading the papers to the provider took too long.');
        }

        return $left;
    }
}
