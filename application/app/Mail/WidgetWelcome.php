<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;

class WidgetWelcome extends Mailable
{
    public function __construct(
        public User $user,
        public string $url,
        public int $expiresInMinutes,
        public ?string $widget,
    ) {
    }

    public function build(): self
    {
        return $this->subject('Ваш аккаунт Clever создан')
            ->view('emails.widget_welcome', [
                'widgetLabel' => $this->widget ? config("widget_lifecycle.labels.{$this->widget}") : null,
            ]);
    }
}
