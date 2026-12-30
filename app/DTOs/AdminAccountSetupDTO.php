<?php

namespace App\DTOs;

use App\Models\User;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-574 (SCRUM-573): the super administrator using the account-setup tools, and whom it is about.
class AdminAccountSetupDTO extends BaseDTO
{
    public ?User $user = null;

    // The account an action is about (an invite sent again); null when creating one.
    public ?int $subjectUserId = null;
}
