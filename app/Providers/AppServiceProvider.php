<?php

namespace App\Providers;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Cashier\Cashier;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();

        /**
         * The page an AI client sends someone to when it asks to be
         * connected to the MCP server, where they allow or refuse it.
         */
        Passport::authorizationView(fn (array $parameters) => response()->view('mcp.authorize', $parameters));

        /**
         * The organization pays, not the person signed in, so it is the
         * customer Stripe knows and the one its webhooks are matched to.
         */
        Cashier::useCustomerModel(Organization::class);
    }

    /**
     * Configure the application's rate limiters.
     */
    protected function configureRateLimiting(): void
    {
        /**
         * Guessing document kinds is billed to the organization's own AI
         * account, so it is capped twice: per person, so one member cannot
         * spend the whole allowance, and per organization, so a team all
         * uploading at once cannot either.
         */
        /**
         * Calls from AI clients connected to the MCP server, per person. A
         * bulk run of a brand's papers is a few hundred calls, not thousands.
         */
        RateLimiter::for('mcp', fn (Request $request): Limit => Limit::perMinute(120)->by('mcp-user:'.$request->user()?->id));

        /**
         * Files sent to MCP upload links. The link is the only credential, so
         * the cap is per address.
         */
        RateLimiter::for('mcp-uploads', fn (Request $request): Limit => Limit::perMinute(120)->by('mcp-uploads:'.$request->ip()));

        RateLimiter::for('ai-suggestions', function (Request $request): array {
            $organization = $request->route('current_organization');

            return [
                Limit::perMinute(10)->by('ai-suggestions-user:'.$request->user()?->id),
                Limit::perMinute(30)->by('ai-suggestions-organization:'.($organization instanceof Organization ? $organization->id : 'none')),
            ];
        });

        /**
         * Reading a product's papers is the most expensive thing an
         * organization's key is used for, and one run already covers every
         * document, so a few an hour is plenty.
         */
        RateLimiter::for('ai-assessments', function (Request $request): array {
            $organization = $request->route('current_organization');

            return [
                Limit::perHour(10)->by('ai-assessments-user:'.$request->user()?->id),
                Limit::perHour(30)->by('ai-assessments-organization:'.($organization instanceof Organization ? $organization->id : 'none')),
            ];
        });

        /**
         * The public product page and its pictures. Generous, because one
         * visit fetches every picture on the page, but capped all the same:
         * the page is open to anyone.
         */
        RateLimiter::for('public-product', fn (Request $request) => Limit::perMinute(120)->by('public-product:'.$request->ip()));

        /**
         * Checking serials. Tighter, because a serial
         * is the one thing on the public side worth guessing at.
         */
        RateLimiter::for('unit-check', fn (Request $request) => Limit::perMinute(30)->by('unit-check:'.$request->ip()));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
