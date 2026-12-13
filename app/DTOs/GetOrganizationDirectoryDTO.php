<?php

namespace App\DTOs;

use MrRobertAmoah\DTO\BaseDTO;

class GetOrganizationDirectoryDTO extends BaseDTO
{
    public ?bool $isProvider = null;

    public ?bool $isConsumer = null;

    // SCRUM-520: part of the name, matched literally (whereContains); null for every one.
    public ?string $search = null;
}
