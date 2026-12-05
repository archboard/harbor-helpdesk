<?php

namespace App\Providers;

use App\Automations\Actions\AddNote;
use App\Automations\Actions\ApplyMacroAction;
use App\Automations\Actions\Assign;
use App\Automations\Actions\MoveDesk;
use App\Automations\Actions\Notify;
use App\Automations\Actions\SendReply;
use App\Automations\Actions\SendWebhook;
use App\Automations\Actions\SetField;
use App\Automations\Actions\SetReminder;
use App\Automations\Actions\SetSlaPolicy;
use App\Automations\Actions\Tags;
use App\Automations\AutomationRegistry;
use App\Automations\EditorScope;
use App\Automations\RunCausation;
use App\Automations\Triggers\CommentAdded;
use App\Automations\Triggers\FieldChanged;
use App\Automations\Triggers\Schedule;
use App\Automations\Triggers\SlaEvent;
use App\Automations\Triggers\TicketCreated;
use App\Automations\Triggers\Webhook;
use App\Http\Controllers\OAuth\ApproveAuthorizationController;
use App\Http\Controllers\OAuth\AuthorizationController;
use App\Mail\GraphTransport;
use App\Mail\WorkspaceTransport;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\BusinessSchedule;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Desk;
use App\Models\Export;
use App\Models\Macro;
use App\Models\Mailbox;
use App\Models\Passkey;
use App\Models\SlaPolicy;
use App\Models\Tag;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketEvent;
use App\Models\TicketReminder;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\OAuth\WorkspaceScopeRepository;
use App\TenantFinders\SingleWorkspaceFinder;
use App\TenantFinders\SubdomainWorkspaceFinder;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use InvalidArgumentException;
use Laravel\Passkeys\Passkeys;
use Laravel\Passport\Bridge\ScopeRepository;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController as PassportApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Passport::$deviceCodeGrantEnabled = false;

        $this->app->singleton(AutomationRegistry::class, fn () => new AutomationRegistry(
            triggers: [TicketCreated::class, CommentAdded::class, FieldChanged::class, SlaEvent::class, Schedule::class, Webhook::class],
            actions: [SetField::class, Tags::class, Assign::class, MoveDesk::class, SetSlaPolicy::class, SetReminder::class, AddNote::class, SendReply::class, ApplyMacroAction::class, Notify::class, SendWebhook::class],
        ));
        $this->app->scoped(RunCausation::class);
        $this->app->scoped(EditorScope::class);
        $this->app->bind(ScopeRepository::class, WorkspaceScopeRepository::class);
        $this->app->bind(PassportAuthorizationController::class, AuthorizationController::class);
        $this->app->bind(PassportApproveAuthorizationController::class, ApproveAuthorizationController::class);
        $this->app->when(AuthorizationController::class)
            ->needs(StatefulGuard::class)
            ->give(fn () => Auth::guard(config('passport.guard')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        AboutCommand::add('Harbor Help', fn (): array => ['Version' => config('harbor.version')]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Mail::extend('workspace', function (): WorkspaceTransport {
            // The platform mailer is the transport's fallback, so pointing it back here would recurse.
            if (config('harbor.mail.platform_mailer') === 'workspace') {
                throw new InvalidArgumentException('HARBOR_PLATFORM_MAILER cannot be "workspace". Use a real mailer such as smtp, postmark or log.');
            }

            return new WorkspaceTransport;
        });

        Mail::extend('graph', fn (array $config): GraphTransport => new GraphTransport($config['mailbox']));

        Passkeys::usePasskeyModel(Passkey::class);

        Relation::enforceMorphMap([
            'user' => User::class,
            'workspace' => Workspace::class,
            'passkey' => Passkey::class,
            'desk' => Desk::class,
            'contact' => Contact::class,
            'ticket' => Ticket::class,
            'ticket_event' => TicketEvent::class,
            'tag' => Tag::class,
            'ticket_comment' => TicketComment::class,
            'attachment' => Attachment::class,
            'ticket_reminder' => TicketReminder::class,
            'custom_field' => CustomField::class,
            'mailbox' => Mailbox::class,
            'automation' => Automation::class,
            'automation_run' => AutomationRun::class,
            'audit_event' => AuditEvent::class,
            'export' => Export::class,
            'macro' => Macro::class,
            'sla_policy' => SlaPolicy::class,
            'webhook' => \App\Models\Webhook::class,
            'webhook_delivery' => WebhookDelivery::class,
            'business_schedule' => BusinessSchedule::class,
            'workspace_invitation' => WorkspaceInvitation::class,
        ]);

        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(120)->by($request->user('api')?->getAuthIdentifier() ?: $request->ip()));

        // Fortify has no limiter slot for these, so the limiter rides on every Fortify route and only counts these two.
        RateLimiter::for('password-reset', fn (Request $request): Limit => $request->routeIs('password.email', 'password.update')
            ? Limit::perMinute(5)->by($request->ip().'|'.Str::lower((string) $request->input('email')))
            : Limit::none());
        RateLimiter::for('webhooks', fn (Request $request): Limit => Limit::perMinute(600)->by($request->ip()));
        RateLimiter::for('platform', fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip()));

        Passport::tokensExpireIn(CarbonImmutable::now()->addHour());
        Passport::refreshTokensExpireIn(CarbonImmutable::now()->addDays(30));

        Passport::authorizationView(fn (array $parameters) => Inertia::render('auth/OAuthAuthorize', [
            'client' => ['id' => $parameters['client']->getKey(), 'name' => $parameters['client']->name],
            'scopes' => array_map(fn (Scope $scope): string => $scope->description, $parameters['scopes']),
            'workspaces' => $parameters['user']->workspaces()->get(['workspaces.id', 'workspaces.name'])
                ->map(fn (Workspace $workspace): array => ['id' => $workspace->id, 'name' => $workspace->name]),
            // Passport's routes don't resolve the workspace, so find it here to pre-tick the one the client came from.
            'currentWorkspaceId' => (config('harbor.multitenant') ? app(SubdomainWorkspaceFinder::class) : app(SingleWorkspaceFinder::class))
                ->findForRequest($parameters['request'])?->id,
            'state' => $parameters['request']->state,
            'authToken' => $parameters['authToken'],
            'csrfToken' => csrf_token(),
        ])->toResponse($parameters['request']));

        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
            if (app()->isProduction()) {
                Log::warning('Lazy loading violation: '.$model::class.'::'.$relation);

                return;
            }

            throw new LazyLoadingViolationException($model, $relation);
        });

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
