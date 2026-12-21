<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use PutYourLightsOn\Blitz\Settings;

class SaveSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return ['settings' => ['sometimes', 'array']];
    }

    protected function prepareForValidation(): void
    {
        $values = $this->input('settings');
        if (!is_array($values)) {
            return;
        }

        $stored = app(Settings::class);
        $defaults = [
            'cacheStorageSettings' => ['folderPath' => '@webroot/cache/blitz'],
            'cacheGeneratorSettings' => ['concurrency' => 3, 'timeout' => 60],
            'cachePurgerSettings' => ['authenticationMethod' => 'apiToken'],
            'deployerSettings' => ['commitMessage' => 'Blitz auto commit', 'commandsBefore' => '', 'commandsAfter' => ''],
        ];
        foreach ($defaults as $key => $driverDefaults) {
            if (!is_array($values[$key] ?? null)) {
                continue;
            }

            // The settings form submits only the driver fields it manages.
            $values[$key] = array_replace_recursive($stored->$key, $values[$key]);
            foreach ($driverDefaults as $option => $default) {
                $values[$key][$option] ??= $default;
            }
        }

        $this->merge(['settings' => $values]);
    }
}
