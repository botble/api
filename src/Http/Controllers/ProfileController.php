<?php

namespace Botble\Api\Http\Controllers;

use Botble\Api\Facades\ApiHelper;
use Botble\Api\Http\Requests\UpdateUserSettingsRequest;
use Botble\Api\Http\Resources\UserResource;
use Botble\Api\Models\UserSetting;
use Botble\Base\Facades\BaseHelper;
use Botble\Base\Http\Responses\BaseHttpResponse;
use Botble\Media\Facades\RvMedia;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProfileController extends BaseApiController
{
    /**
     * Get the user profile information.
     *
     * @group Profile
     * @authenticated
     */
    public function getProfile(Request $request, BaseHttpResponse $response)
    {
        return $response->setData(new UserResource($request->user()));
    }

    /**
     * Update Avatar
     *
     * @bodyParam avatar file required Avatar file.
     *
     * @group Profile
     * @authenticated
     */
    public function updateAvatar(Request $request, BaseHttpResponse $response)
    {
        $validator = Validator::make($request->all(), [
            'avatar' => RvMedia::imageValidationRule(),
        ]);

        if ($validator->fails()) {
            return $response
                ->setError()
                ->setCode(422)
                ->setMessage(__('Data invalid!') . ' ' . implode(' ', $validator->errors()->all()) . '.');
        }

        try {
            $file = RvMedia::handleUpload($request->file('avatar'), 0, 'users');
            if (Arr::get($file, 'error') !== true) {
                $user = $request->user();
                $user->update(['avatar' => $file['data']->url]);

                return $response
                    ->setData([
                        'avatar' => $user->avatar_url,
                    ])
                    ->setMessage(__('Update avatar successfully!'));
            }

            return $response
                ->setError()
                ->setMessage(__('Update failed!'));
        } catch (Exception $ex) {
            report($ex);

            return $response
                ->setError()
                ->setMessage(__('Something went wrong. Please try again.'));
        }
    }

    /**
     * Update profile
     *
     * @bodyParam name string required Name.
     * @bodyParam email string Email. A new address needs old_password.
     * @bodyParam old_password string The current password, required to change the email.
     * @bodyParam dob date nullable Date of birth (format: Y-m-d).
     * @bodyParam gender string Gender (male, female, other).
     * @bodyParam description string Description
     * @bodyParam phone string required Phone.
     *
     * @group Profile
     * @authenticated
     */
    public function updateProfile(Request $request, BaseHttpResponse $response)
    {
        $user = $request->user();
        $userId = $user->getKey();

        $validator = Validator::make($request->input(), [
            'first_name' => ['nullable', 'required_without:name', 'string', 'max:120', 'min:2'],
            'last_name' => ['nullable', 'required_without:name', 'string', 'max:120', 'min:2'],
            'name' => ['nullable', 'required_without:first_name', 'string', 'max:120', 'min:2'],
            'phone' => ['nullable', 'string', ...BaseHelper::getPhoneValidationRule(true)],
            'dob' => ['nullable', 'string', 'sometimes', 'date_format:' . BaseHelper::getDateFormat(), 'max:20'],
            'gender' => ['nullable', 'string', Rule::in(['male', 'female', 'other'])],
            'description' => ['nullable', 'string', 'max:1000'],
            'email' => [
                'nullable',
                'email',
                'max:60',
                'min:6',
                'unique:' . ApiHelper::getTable() . ',email,' . $userId,
            ],
        ]);

        if ($validator->fails()) {
            return $response
                ->setError()
                ->setCode(422)
                ->setMessage(__('Data invalid!') . ' ' . implode(' ', $validator->errors()->all()) . '.');
        }

        try {
            $data = $validator->validated();

            // The email is where password resets go: changing it needs the current password, so
            // a leaked token alone cannot take the account over.
            $newEmail = $data['email'] ?? null;
            $emailChanged = $newEmail && strcasecmp((string) $newEmail, (string) $user->email) !== 0;

            if (
                $emailChanged
                && ! Hash::check((string) $request->input('old_password'), $user->getAuthPassword())
            ) {
                return $response
                    ->setError()
                    ->setCode(422)
                    ->setMessage(__('Current password is not valid!'));
            }

            $user->fill($data);
            if (! empty($data['dob'])) {
                $user->dob = Carbon::parse($data['dob']);
            }

            // Like after a sign-up: nobody has proved the new address yet. This token keeps working.
            $needsVerification = $emailChanged
                && ApiHelper::getConfig('verify_email')
                && array_key_exists('confirmed_at', $user->getAttributes())
                && method_exists($user, 'sendEmailVerificationNotification');

            if ($needsVerification) {
                $user->confirmed_at = null;

                if (array_key_exists('email_verify_token', $user->getAttributes())) {
                    $user->email_verify_token = Hash::make(Str::random(32));
                }
            }

            $user->save();

            if ($needsVerification) {
                rescue(fn () => $user->sendEmailVerificationNotification());
            }

            return $response
                ->setData(new UserResource($request->user()))
                ->setMessage(__('Update profile successfully!'));
        } catch (Exception $ex) {
            report($ex);

            return $response
                ->setError()
                ->setMessage(__('Something went wrong. Please try again.'));
        }
    }

    /**
     * Update password
     *
     * @bodyParam password string required The new password of user.
     * @bodyParam old_password string required The current password of user.
     *
     * @group Profile
     * @authenticated
     */
    public function updatePassword(Request $request, BaseHttpResponse $response)
    {
        $validator = Validator::make($request->input(), [
            'password' => ['required', 'string', 'min:6', 'max:60'],
            'old_password' => ['required', 'string', 'min:6', 'max:60'],
        ]);

        if ($validator->fails()) {
            return $response
                ->setError()
                ->setCode(422)
                ->setMessage(__('Data invalid!') . ' ' . implode(' ', $validator->errors()->all()) . '.');
        }

        if (! Hash::check($request->input('old_password'), $request->user()->getAuthPassword())) {
            return $response
                ->setError()
                ->setCode(403)
                ->setMessage(__('Current password is not valid!'));
        }

        $request->user()->update([
            'password' => Hash::make($request->input('password')),
        ]);

        return $response->setMessage(__('Update password successfully!'));
    }

    /**
     * Get user settings
     *
     * @group Profile
     * @authenticated
     */
    public function getSettings(Request $request, BaseHttpResponse $response)
    {
        $user = $request->user();
        $userType = $this->getUserType($user);

        $settings = UserSetting::getUserSettings($userType, $user->getKey());

        // Set default values for common settings
        $defaultSettings = [
            'biometric_enabled' => false,
            'notification_enabled' => true,
            'language' => 'en',
            'currency' => 'USD',
            'theme' => 'light',
            'timezone' => 'UTC',
        ];

        $settings = array_merge($defaultSettings, $settings);

        return $response->setData($settings);
    }

    /**
     * Update user settings
     *
     * @bodyParam biometric_enabled boolean Enable/disable biometric authentication.
     * @bodyParam notification_enabled boolean Enable/disable notifications.
     * @bodyParam language string User's preferred language.
     * @bodyParam currency string User's preferred currency.
     * @bodyParam theme string User's preferred theme (light, dark, auto).
     * @bodyParam timezone string User's timezone.
     *
     * @group Profile
     * @authenticated
     */
    public function updateSettings(UpdateUserSettingsRequest $request, BaseHttpResponse $response)
    {
        try {
            $user = $request->user();
            $userType = $this->getUserType($user);

            $validatedData = $request->validated();

            // Update each setting individually
            foreach ($validatedData as $key => $value) {
                UserSetting::setUserSetting($userType, $user->getKey(), $key, $value);
            }

            // Get updated settings to return
            $updatedSettings = UserSetting::getUserSettings($userType, $user->getKey());

            return $response
                ->setData([
                    'message' => __('Settings updated successfully!'),
                    'settings' => $updatedSettings,
                ])
                ->setMessage(__('Settings updated successfully!'));
        } catch (Exception $ex) {
            report($ex);

            return $response
                ->setError()
                ->setMessage(__('Something went wrong. Please try again.'));
        }
    }

    /**
     * Get user type based on model class
     */
}
