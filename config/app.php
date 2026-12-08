<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuthServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application. This value is used when the
    | framework needs to place the application's name in a notification or
    | any other location as required by the application or its packages.
    |
    */

    'name' => env('APP_NAME', 'Globe Transport'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | your application so that it is used when running Artisan tasks.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    'asset_url' => env('ASSET_URL'),

    'concours_domain' => env('DOMAIN_CONCOURS', 'concourssefsugb.app'),
    'gp_domain' => env('DOMAIN_GP', 'globaltransports.app'),
    'public_website_domain' => env('DOMAIN_PUBLIC_WEBSITE', 'globeonetransport.app'),
    'ambassador_domain' => env('DOMAIN_AMBASSADOR', 'ambassadeurs.globeonetransport.app'),
    // Back-office domain; the amicales' own admin space lives on its "amicales." subdomain.
    'admin_domain' => env('DOMAIN_ADMIN', 'globeonetransport.app'),
    'amicale_admin_domain' => 'amicales.'.env('DOMAIN_ADMIN', 'globeonetransport.app'),

    /*
     * Full-HTML response cache for the read-only public website pages (caravane list, home).
     * Served by App\Http\Middleware\CachePublicHtmlResponse; invalidated on any Départ / Bus /
     * Trajet / PromotionalMessage / Vehicule change (not on bookings — seat "complet" status is
     * allowed to lag by up to the TTL, and the booking backend revalidates it anyway).
     */
    'public_page_cache_enabled' => env('PUBLIC_PAGE_CACHE_ENABLED', true),
    'public_page_cache_ttl' => (int) env('PUBLIC_PAGE_CACHE_TTL', 60),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. We have gone
    | ahead and set this to a sensible default for you out of the box.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by the translation service provider. You are free to set this value
    | to any of the locales which will be supported by the application.
    |
    */

    'locale' => 'fr',

    /*
    |--------------------------------------------------------------------------
    | Application Fallback Locale
    |--------------------------------------------------------------------------
    |
    | The fallback locale determines the locale to use when the current one
    | is not available. You may change the value to correspond to any of
    | the language folders that are provided through your application.
    |
    */

    'fallback_locale' => 'fr',

    /*
    |--------------------------------------------------------------------------
    | Faker Locale
    |--------------------------------------------------------------------------
    |
    | This locale will be used by the Faker PHP library when generating fake
    | data for your database seeds. For example, this will be used to get
    | localized telephone numbers, street address information and more.
    |
    */

    'faker_locale' => 'fr_FR',

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is used by the Illuminate encrypter service and should be set
    | to a random, 32 character string, otherwise these encrypted strings
    | will not be safe. Please do this before deploying an application!
    |
    */

    'key' => env('APP_KEY'),

    'cipher' => 'AES-256-CBC',

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => 'file',
        // 'store' => 'redis',
    ],

    /*
    |--------------------------------------------------------------------------
    | Autoloaded Service Providers
    |--------------------------------------------------------------------------
    |
    | The service providers listed here will be automatically loaded on the
    | request to your application. Feel free to add your own services to
    | this array to grant expanded functionality to your applications.
    |
    */

    'providers' => ServiceProvider::defaultProviders()->merge([
        /*
         * Package Service Providers...
         */

        /*
         * Application Service Providers...
         */
        AppServiceProvider::class,
        AuthServiceProvider::class,
        // App\Providers\BroadcastServiceProvider::class,
        EventServiceProvider::class,
        FortifyServiceProvider::class,
        RouteServiceProvider::class,
    ])->toArray(),

    /*
    |--------------------------------------------------------------------------
    | Class Aliases
    |--------------------------------------------------------------------------
    |
    | This array of class aliases will be registered when this application
    | is started. However, feel free to register as many as you wish as
    | the aliases are "lazy" loaded so they don't hinder performance.
    |
    */

    'aliases' => Facade::defaultAliases()->merge([
        // 'Example' => App\Facades\Example::class,
    ])->toArray(),
    'orange_api_client_id' => env('ORANGE_API_CLIENT_ID'),
    'orange_api_client_secret' => env('ORANGE_API_CLIENT_SECRET'),
    'orange_api_sender_name' => env('ORANGE_API_SENDER_NAME'),
    'orange_api_sender_number' => env('ORANGE_API_SENDER_NUMBER'),

    'wave_key' => env('WAVE_KEY'),
    'wave_webhook_secret' => env('WAVE_WEBHOOK_SECRET'),
    // Départs shown per page on the back-office list; each one renders ~50 components, so this bounds request memory.
    'back_office_departs_per_page' => (int) env('BACK_OFFICE_DEPARTS_PER_PAGE', 15),
    'om_api_key_base_64_encoded' => env('OM_API_KEY_BASE_64_ENCODED'),
    'om_api_client_id' => env('OM_API_CLIENT_ID'),
    'om_api_client_secret' => env('OM_API_CLIENT_SECRET'),
    'om_merchant_msisdn' => env('OM_MERCHANT_MSISDN'),
    'om_merchant_code' => env('OM_MERCHANT_CODE'),
    'om_merchant_encrypted_pin' => env('OM_MERCHANT_ENCRYPTED_PIN'),
    'om_secret_code' => env('OM_SECRET_CODE'),
    // Real money leaves the merchant account: enable in production only.
    'om_refunds_enabled' => (bool) env('OM_REFUNDS_ENABLED', false),

];
