<?php

namespace Botble\Api\Supports;

use App\Models\User;
use Botble\ACL\Models\User as AdminUser;
use Botble\Base\Models\BaseModel;
use Illuminate\Database\Eloquent\Model;

class ApiHelper
{
    public function modelName(): string
    {
        return (string) $this->getConfig('model', User::class);
    }

    public function setModelName(string $modelName): self
    {
        config(['packages.api.api.provider.model' => $modelName]);

        return $this;
    }

    public function guard(): ?string
    {
        return $this->getConfig('guard');
    }

    public function passwordBroker(): ?string
    {
        return $this->getConfig('password_broker');
    }

    public function getConfig(string $key, $default = null): ?string
    {
        return config('packages.api.api.provider.' . $key, $default);
    }

    public function setConfig(array $config)
    {
        return config(['packages.api.api.provider' => $config]);
    }

    public function newModel(): ?Model
    {
        $model = $this->modelName();

        if (! $model || ! class_exists($model)) {
            return new BaseModel();
        }

        return new $model();
    }

    /**
     * True when no plugin (ecommerce, member, real-estate...) has set a customer model, so the
     * API still points at the admin users table. Public account endpoints must stay closed then.
     */
    /**
     * Google's OAuth token endpoints. A service account file may only point here: the
     * Google auth library POSTs a signed JWT to whatever token_uri the file names.
     */
    public function isGoogleTokenUri(mixed $uri): bool
    {
        return in_array($uri, [
            'https://oauth2.googleapis.com/token',
            'https://accounts.google.com/o/oauth2/token',
        ], true);
    }

    public function isAdminModel(): bool
    {
        return is_a($this->modelName(), AdminUser::class, true);
    }

    /**
     * Same rule as the web login of each product: ecommerce / car-rental customers are locked
     * with status "locked", real-estate accounts with a blocked_at date. Raw attributes are
     * read so a model without these columns never throws.
     */
    public function isBlocked(Model $user): bool
    {
        $attributes = $user->getAttributes();

        $isBlocked = ($attributes['status'] ?? null) === 'locked' || ! empty($attributes['blocked_at']);

        return (bool) apply_filters('api_login_user_is_blocked', $isBlocked, $user);
    }

    public function getTable(): string
    {
        return $this->newModel()->getTable();
    }

    public function enabled(): bool
    {
        return setting('api_enabled', 0) == 1;
    }

    public function getApiKey(): ?string
    {
        $apiKey = setting('api_key');

        return $apiKey ? trim($apiKey) : null;
    }

    public function hasApiKey(): bool
    {
        return ! empty($this->getApiKey());
    }
}
