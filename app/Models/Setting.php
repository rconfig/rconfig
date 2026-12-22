<?php

namespace App\Models;

use App\Casts\EncryptStringCast;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use HasFactory;

    public $table = 'settings';
    protected $guarded = [];

    /**
     * Stored secrets are never serialised into an API response. Code that needs
     * them reads the attribute directly, for example MailConfigService.
     *
     * @var list<string>
     */
    protected $hidden = [
        'mail_password',
        'defaultDevicePassword',
        'defaultEnablePassword',
    ];

    protected $casts = [
        'defaultDevicePassword' => EncryptStringCast::class,
        'defaultEnablePassword' => EncryptStringCast::class,
        'mail_password' => EncryptStringCast::class,
        'config_compare_settings' => 'array',
    ];
}
