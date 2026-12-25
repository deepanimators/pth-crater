<?php

namespace Modules\Approvals\Mail;

use Illuminate\Mail\Mailable;

/** Plain notification through the application's configured mailer (SES in production). */
class ApprovalNotificationMail extends Mailable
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
