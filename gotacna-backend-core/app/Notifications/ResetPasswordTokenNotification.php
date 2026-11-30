<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordTokenNotification extends Notification
{
    use Queueable;

    public function __construct(public string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Recupera tu contraseña de Go-Tacna')
            ->line('Usa este token en la aplicación para establecer una contraseña nueva:')
            ->line($this->token)
            ->line('El token vence en 60 minutos. Si no solicitaste el cambio, ignora este mensaje.');
    }
}
