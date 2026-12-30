<?php

namespace App\Services;

use App\Actions\Contact\CreateContactAction;
use App\Actions\Contact\EnsureCanCreateContactAction;
use App\Actions\Contact\EnsureContactDataIsValidAction;
use App\Actions\EnsureAddedbyIsValidAction;
use App\DTOs\CreateContactDTO;

class ContactService extends Service
{
    public function createContact(CreateContactDTO $createContactDTO)
    {
        EnsureAddedbyIsValidAction::new()->execute(
            $createContactDTO,
            'You are not allowed to use the account to add a contact.'
        );

        EnsureCanCreateContactAction::new()->execute($createContactDTO);

        EnsureContactDataIsValidAction::new()->execute($createContactDTO);

        $contact = CreateContactAction::new()->execute($createContactDTO);

        // AppService::new()->alertAdminWithContact($contact);

        return $contact;
    }
}
