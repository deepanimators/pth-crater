<?php

namespace Crater\Mail;

use Illuminate\Mail\Mailable;

/** Plain confirmation e-mails of the in-app account deletion flow (requested, cancelled, completed). Product name: TUC Book. */
class AccountDeletionMail extends Mailable
{
    public $subjectLine;
    public $body;

    public function __construct(string $subjectLine, string $body)
    {
        $this->subjectLine = $subjectLine;
        $this->body = $body;
    }

    public function build()
    {
        return $this->subject($this->subjectLine)->html('<p>'.nl2br(htmlspecialchars($this->body, ENT_QUOTES, 'UTF-8')).'</p>');
    }
}
