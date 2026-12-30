<?php

namespace App\Http\Controllers;

use App\Actions\GetModelWithModelNameAndIdAction;
use App\DTOs\CreateContactDTO;
use App\Http\Resources\ContactResource;
use App\Services\ContactService;
use Illuminate\Http\Request;
use Throwable;

class ContactController extends Controller
{
    public function createContact(Request $request)
    {
        try {
            $contact = ContactService::new()->createContact(
                CreateContactDTO::new()->fromArray([
                    'user' => $request->user(),
                    'content' => $request->content,
                    'name' => $request->name,
                    'organisation' => $request->organisation,
                    'email' => $request->email,
                    'type' => $request->type,
                    'addedby' => GetModelWithModelNameAndIdAction::new()->execute($request->addedbyType, $request->addedbyId),
                ])
            );

            return $this->successResponse($request, ['contact' => new ContactResource($contact)]);
        } catch (Throwable $th) {

            return $this->failureResponse($request, $th);
        }
    }
}
