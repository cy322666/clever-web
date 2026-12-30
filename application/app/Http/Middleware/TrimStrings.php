<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * The names of the attributes that should not be trimmed.
     *
     * @var array<int, string>
     */
    protected $except = [
        'current_password',
        'password',
        'password_confirmation',
        // Spaces and line breaks are part of the HTTP payload in the editor and debugger.
        'document.definition.actions.*.config.multipart_fields.*.value',
        'definition.actions.*.config.multipart_fields.*.value',
    ];
}
