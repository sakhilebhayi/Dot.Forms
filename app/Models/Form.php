<?php

namespace App\Models;

use App\Models\Concerns\HasTeamScope;
use App\Services\PublicFormCache;
use App\Support\RespondentFiles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * @property int $id
 * @property int $team_id
 * @property int|null $user_id
 * @property string $title
 * @property string|null $description
 * @property string $slug
 * @property array<string, mixed>|null $settings
 * @property bool $is_published
 * @property Carbon|null $published_at
 * @property Carbon|null $archived_at
 * @property string|null $logo_path
 * @property int $views_count
 * @property int $starts_count
 * @property-read Team|null $team
 * @property-read User|null $user
 */
class Form extends Model
{
    use HasFactory;
    use HasTeamScope;

    protected static function booted(): void
    {
        // EA-3 (D-02): deleting a form deletes its copies one by one (so each copy's
        // files go too), then whatever is left in its private folder.
        static::deleting(function (Form $form): void {
            $form->submissions()->chunkById(200, fn ($copies) => $copies->each->delete());
        });
        static::deleted(fn (Form $form) => RespondentFiles::deleteForm((int) $form->id));

        // The public view caches this form by slug (see PublicFormCache):
        // any save or delete, including publish/unpublish/archive/close and
        // a slug change, must drop the cached copy under both the new and
        // the previous slug.
        static::saved(fn (Form $form) => $form->forgetPublicCache());

        // Actionable workflows W2: a form made for an InfoDot process step tells InfoDot when it is published, taken out
        // of use, archived or deleted. Who published it is kept on the step's row.
        static::saved(function (Form $form): void {
            if (! $form->wasChanged(['published_at', 'archived_at'])) {
                return;
            }
            if ($form->wasChanged('published_at') && $form->published_at !== null) {
                FormsInfoDotWork::where('form_id', $form->id)->update(['published_by' => Auth::id()]);
            }
            FormsInfoDotWork::reportFor((int) $form->id);
        });
        static::deleting(fn (Form $form) => FormsInfoDotWork::reportFor((int) $form->id));
        static::deleted(fn (Form $form) => $form->forgetPublicCache());
    }

    /**
     * Drop the cached public/preview copy of this form. Model events call
     * this already; call it directly after a bulk query that bypasses them
     * (e.g. $form->fields()->delete()).
     */
    public function forgetPublicCache(): void
    {
        PublicFormCache::forget($this->slug, $this->getOriginal('slug'));
    }

    /**
     * Drop the cached public/preview copy of every form a team or user owns.
     * Deleting a team or user removes their forms through database cascades,
     * which fire no Form events, so Team/User call this before they go.
     */
    public static function forgetPublicCacheFor(string $ownerColumn, int|string $ownerId): void
    {
        PublicFormCache::forget(...static::withoutTeamScope()->where($ownerColumn, $ownerId)->pluck('slug')->all());
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'user_id',
        'title',
        'slug',
        'description',
        'logo_path',
        'views_count',
        'starts_count',
        'current_version',
        'settings',
        'is_published',
        'published_at',
        'archived_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
            'views_count' => 'integer',
            'starts_count' => 'integer',
            'current_version' => 'integer',
        ];
    }

    /**
     * Get the team that owns the form.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the user that created the form.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get all fields for the form.
     *
     * @return HasMany<FormField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(FormField::class);
    }

    /**
     * Get all submissions for the form.
     *
     * @return HasMany<FormSubmission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(FormSubmission::class);
    }

    /**
     * Get all AI suggestions linked to the form.
     *
     * @return HasMany<AiSuggestion, $this>
     */
    public function aiSuggestions(): HasMany
    {
        return $this->hasMany(AiSuggestion::class);
    }

    /**
     * The form's approval chain, in order. None means the single stamp, as before chains.
     *
     * @return HasMany<FormApprovalStep, $this>
     */
    public function approvalSteps(): HasMany
    {
        return $this->hasMany(FormApprovalStep::class)->orderBy('position');
    }

    /**
     * Who may set the approval chain: the same people who may hand out form roles (the form's creator, the team owner
     * or a form owner). An editor may not, or they could name themselves as the approver.
     */
    public function canManageApprovalChainBy(User $user): bool
    {
        return $this->isApprover($user);
    }

    /**
     * @return HasMany<FormUserRole, $this>
     */
    public function userRoles(): HasMany
    {
        return $this->hasMany(FormUserRole::class);
    }

    /** @return HasMany<FormIntegration, $this> */
    public function integrations(): HasMany
    {
        return $this->hasMany(FormIntegration::class);
    }

    /**
     * Narrower than editableBy() -- an editor can propose an integration
     * URL, but only an owner-equivalent user may approve it. Reuses the
     * same three-way check editableBy() uses for its owner-equivalent
     * branch (form creator, team owner) and additionally accepts an
     * explicit FormUserRole of 'owner' (not 'editor').
     */
    public function isApprover(User $user): bool
    {
        // EA-1: every form-level right starts with membership of the form's team. A
        // creator who left the company, or a form role pointing at an outsider, grants
        // nothing.
        if (! $this->team || ! $user->belongsToTeam($this->team)) {
            return false;
        }

        if ((int) $this->user_id === (int) $user->id || $user->ownsTeam($this->team)) {
            return true;
        }

        $role = $this->userRoles()->where('user_id', $user->id)->value('role');

        return $role === 'owner';
    }

    /** @return HasMany<FormVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(FormVersion::class);
    }

    /**
     * Guard against a form/team mismatch in route parameters. Every
     * Livewire component bound as Component::mount(Team $team, Form $form)
     * relies on Laravel's implicit route-model binding to resolve $form
     * independently of $team, so a URL like
     * /teams/{other-team}/forms/{form-belonging-to-a-different-team}/...
     * would otherwise resolve both models successfully and only leak data
     * if nobody checks that $form actually belongs to $team. This was
     * previously duplicated ad-hoc as
     * `abort_unless((int) $form->team_id === (int) $team->id, 404)` in
     * Builder, Submissions, AiFieldSuggestion and AiAnalytics -- centralized
     * here so future mount() methods can't forget the check.
     */
    public function assertBelongsToTeam(Team $team): void
    {
        abort_unless((int) $this->team_id === (int) $team->id, 404);
    }

    public function editableBy(User $user): bool
    {
        if (! $this->team || ! $user->belongsToTeam($this->team)) {
            return false;
        }

        if ((int) $this->user_id === (int) $user->id || $user->ownsTeam($this->team)) {
            return true;
        }

        $role = $this->userRoles()->where('user_id', $user->id)->value('role');

        return in_array($role, ['owner', 'editor'], true);
    }

    public function viewableSubmissionsBy(User $user): bool
    {
        if (! $this->team || ! $user->belongsToTeam($this->team)) {
            return false;
        }

        if ($this->editableBy($user)) {
            return true;
        }

        $role = $this->userRoles()->where('user_id', $user->id)->value('role');

        return in_array($role, ['viewer'], true);
    }

    /**
     * EA-1 (S-04): who may READ this form's copies (team owner, admin/editor/viewer team
     * roles, or a form role). Re-checked on every desk request, not only at mount.
     */
    public function canViewSubmissionsBy(User $user): bool
    {
        if (! $this->team || ! $user->belongsToTeam($this->team)) {
            return false;
        }

        return $user->can('canViewSubmissions', $this->team) || $this->viewableSubmissionsBy($user);
    }

    /**
     * EA-1 (S-04): who may CHANGE copies -- status, stamp, assignment, note, delete.
     * Team owner and the team roles that may edit forms (admin, editor), or a form
     * role of owner/editor. Viewers read only.
     */
    public function canManageSubmissionsBy(User $user): bool
    {
        if (! $this->team || ! $user->belongsToTeam($this->team)) {
            return false;
        }

        return $user->can('canEditForm', $this->team) || $this->editableBy($user);
    }

    /**
     * EA-1 (S-03): who may grant or remove form roles. Only an approver (the form's
     * creator, the team owner, or a form owner) -- and only the team owner or the
     * form's creator may hand out the owner role itself.
     */
    public function canManageRolesBy(User $user): bool
    {
        return $this->isApprover($user);
    }

    public function availableCollaborators(): Collection
    {
        $members = $this->team->users()->get();

        $owner = $this->team->owner;
        if ($owner instanceof User && ! $members->contains('id', $owner->getKey())) {
            $members->prepend($owner);
        }

        return $members->unique('id')->values();
    }
}
