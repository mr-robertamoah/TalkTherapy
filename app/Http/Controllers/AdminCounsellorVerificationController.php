<?php

namespace App\Http\Controllers;

use App\Actions\CounsellorVerification\RevokeCounsellorVerificationAction;
use App\Http\Resources\CounsellorVerificationEventResource;
use App\Models\Counsellor;
use App\Support\AdminAuthority;
use App\Support\CounsellorVerification;
use Illuminate\Http\Request;
use Throwable;

// SCRUM-31: the admin side of counsellor verification renewals -- each counsellor's history, and revoking. Who is
// due, ended or revoked is listed on the page itself (SCRUM-555: GetVerificationRenewalsForAdminAction). Behind the
// `admin` middleware (routes/api.php); revoking checks again (EnsureCanRevokeCounsellorVerificationAction).
class AdminCounsellorVerificationController extends Controller
{
    private const PER_PAGE = 20;

    public function events(Request $request, int $counsellorId)
    {
        $counsellor = Counsellor::withTrashed()->findOrFail($counsellorId);

        // Not one's own (who answered or revoked theirs is for the other administrators).
        abort_if((int) $counsellor->user_id === $request->user()->id, 404);
        // SCRUM-587: nor a counsellor caring for them or a ward (the same answer: not theirs to see).
        abort_if(AdminAuthority::involvedWithCounsellor($request->user(), $counsellor), 404);

        return CounsellorVerificationEventResource::collection(
            $counsellor->verificationEvents()->with('actor')->latest('id')->paginate(self::PER_PAGE)
        );
    }

    public function revoke(Request $request, int $counsellorId)
    {
        try {
            $counsellor = RevokeCounsellorVerificationAction::new()->execute(
                $request->user(),
                Counsellor::query()->findOrFail($counsellorId),
                $request->input('reason'),
            );

            return $this->successResponse($request, [
                'status' => true,
                'verification' => CounsellorVerification::projection($counsellor, $request->user()),
            ]);
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
