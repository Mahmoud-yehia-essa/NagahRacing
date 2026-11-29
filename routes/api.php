<?php

use App\Http\Controllers\AppVersionController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CamelWorkerController;
use App\Http\Controllers\SubUserController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\FestivalController;
use App\Http\Controllers\FestivalPointController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\GroubController;
use App\Http\Controllers\LiveBroadcastController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\NominationController;
use App\Http\Controllers\NotificationForAppController;
use App\Http\Controllers\PriceController;
use App\Http\Controllers\PrizeController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\RoundController;
use App\Http\Controllers\SliderController;
use App\Http\Controllers\TrainingSessionController;
use App\Http\Controllers\SponsorController;
use App\Http\Controllers\SubscriptionPlanController;
use App\Http\Controllers\UserSubscriptionController;
use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TrackingController;

use App\Events\CallSignalEvent;
use TaylanUnutmaz\AgoraTokenBuilder\RtcTokenBuilder;

Route::post('/send-call-signal', function (Request $request) {
    $token = null;
    $type = $request->type ?? 'incoming';
    $channelName = (string)($request->channel_name ?? '');
    $receiverRole = $request->input('receiver_role'); // 'worker' | 'owner' | null

    if ($type === 'incoming' && $channelName !== '') {
        $appId = env('AGORA_APP_ID', 'ef9e5a926d004b088553a928bd9101fa');
        $appCertificate = env('AGORA_APP_CERTIFICATE');

        if (!empty($appId) && !empty($appCertificate)) {
            $uid = 0;
            $role = RtcTokenBuilder::RolePublisher;

            $expireTimeInSeconds = 3600;
            $currentTimestamp = now()->getTimestamp();
            $privilegeExpiredTs = $currentTimestamp + $expireTimeInSeconds;

            $token = RtcTokenBuilder::buildTokenWithUid(
                $appId,
                $appCertificate,
                $channelName,
                $uid,
                $role,
                $privilegeExpiredTs
            );
        }

        \Illuminate\Support\Facades\Cache::put("call_state_{$channelName}", [
            'status'      => 'ringing',
            'channel'     => $channelName,
            'caller_id'   => $request->caller_id,
            'receiver_id' => $request->receiver_id,
            'started_at'  => now()->getTimestamp(),
        ], 90);
    } elseif ($channelName !== '' && $type === 'accept') {
        $prev = \Illuminate\Support\Facades\Cache::get("call_state_{$channelName}", []);
        \Illuminate\Support\Facades\Cache::put("call_state_{$channelName}", array_merge($prev, [
            'status'      => 'accepted',
            'accepted_at' => now()->getTimestamp(),
        ]), 3600);
    } elseif ($channelName !== '' && in_array($type, ['hangup', 'reject'], true)) {
        $prev = \Illuminate\Support\Facades\Cache::get("call_state_{$channelName}", []);
        \Illuminate\Support\Facades\Cache::put("call_state_{$channelName}", array_merge($prev, [
            'status'   => $type,
            'ended_at' => now()->getTimestamp(),
        ]), 300);
    }

    // إرسال الإشارة عبر الويب سوكيت للمستقبل فوراً
    try {
        broadcast(new CallSignalEvent(
            $channelName,            // اسم الغرفة المولّد تلقائياً
            $request->caller_name,   // اسم الشخص المتصل
            $request->receiver_id,   // ID المستخدم المستقبِل
            $type,
            $request->caller_id,     // ID المتصل
            $token,                  // التوكن
            $request->caller_photo,  // صورة المتصل
            $receiverRole            // دور المستقبل لمنع تداخل معرفات الملاك والعمال
        ));
    } catch (\Exception $e) {
        \Illuminate\Support\Facades\Log::warning("send-call-signal WebSocket broadcast failed: " . $e->getMessage());
    }

    // إرسال إشعار FCM للمستقبل ليعمل حتى والتطبيق مغلق أو في الخلفية
    if (!empty($request->receiver_id) && in_array($type, ['incoming', 'hangup', 'reject'], true)) {
        try {
            $receiverToken = null;
            if ($receiverRole === 'worker') {
                $worker = \App\Models\CamelWorker::find($request->receiver_id);
                $receiverToken = $worker ? ($worker->token ?: null) : null;
            } elseif ($receiverRole === 'owner') {
                $user = \App\Models\User::find($request->receiver_id);
                $receiverToken = $user ? ($user->token ?: ($user->firebase_token ?? null)) : null;
            } else {
                // Legacy fallback: incoming calls target workers; hangup/reject checks worker first if incoming
                $worker = \App\Models\CamelWorker::find($request->receiver_id);
                if ($worker && !empty($worker->token)) {
                    $receiverToken = $worker->token;
                } else {
                    $user = \App\Models\User::find($request->receiver_id);
                    if ($user && !empty($user->token)) {
                        $receiverToken = $user->token;
                    }
                }
            }

            \Illuminate\Support\Facades\Log::info("send-call-signal: type={$type}, role={$receiverRole}, receiver_id={$request->receiver_id}, found_token=" . (!empty($receiverToken) ? substr($receiverToken, 0, 15) . "..." : "NONE"));
            if (!empty($receiverToken)) {
                $fcm = new \App\Services\FirebaseNotificationService();
                if ($type === 'incoming') {
                    $pushResult = $fcm->sendCallNotification(
                        $receiverToken,
                        $request->caller_name,
                        $channelName,
                        $token,
                        $request->caller_id,
                        $request->caller_photo
                    );
                    \Illuminate\Support\Facades\Log::info("send-call-signal: FCM call push result: " . json_encode($pushResult));
                } elseif (in_array($type, ['hangup', 'reject'], true)) {
                    $fcm->sendCallCancelNotification(
                        $receiverToken,
                        $channelName
                    );
                }
            } else {
                \Illuminate\Support\Facades\Log::warning("send-call-signal: No device token found for receiver_id={$request->receiver_id}");
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning("send-call-signal FCM push failed: " . $e->getMessage());
        }
    }

    return response()->json([
        'success' => true,
        'token' => $token,
    ]);
});

Route::get('/call-status', function (Request $request) {
    $channelName = (string)($request->query('channel_name') ?? '');
    if ($channelName === '') {
        return response()->json(['success' => false, 'status' => 'invalid'], 422);
    }
    $state = \Illuminate\Support\Facades\Cache::get("call_state_{$channelName}");
    if (!$state || !is_array($state)) {
        return response()->json([
            'success' => true,
            'status'  => 'unknown',
        ]);
    }
    $status = $state['status'] ?? 'ringing';
    $startedAt = (int)($state['started_at'] ?? 0);
    if ($status === 'ringing' && $startedAt > 0 && (now()->getTimestamp() - $startedAt) > 65) {
        $status = 'expired';
    }
    return response()->json([
        'success' => true,
        'status'  => $status,
        'state'   => $state,
    ]);
});


// PostMan URL for V1 remote : https://chraimba.net/admin-dashboard/public

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');




Route::post('/tracking/update', [TrackingController::class, 'updateLocation']);



 Route::post('social/login',[UserController::class,'socialLoginApi']);




 Route::post('/login',[UserController::class,'loginApiV2']);
    Route::post('/register',[UserController::class,'registerApiV2']);
    Route::post('/owner/register',[UserController::class,'registerOwnerApi']);
    Route::post('/owner/login',[UserController::class,'loginOwnerApi']);
    Route::post('/owner/social/login',[UserController::class,'socialLoginOwnerApi']);
    Route::post('/owner/check-status',[UserController::class,'checkOwnerStatusApi']);
    Route::post('/owner/camel-worker/add', [CamelWorkerController::class, 'addWorkerApi']);
    Route::post('/owner/sub-user/add', [SubUserController::class, 'addSubUserApi']);
    Route::post('/owner/sub-user/delete', [SubUserController::class, 'deleteSubUserApi']);
    Route::post('/owner/sub-users', [SubUserController::class, 'getSubUsersByOwnerApi']);
    Route::post('/owner/camel-worker/edit', [CamelWorkerController::class, 'updateWorkerApi']);
    Route::post('/owner/camel-worker/delete', [CamelWorkerController::class, 'deleteWorkerApi']);
    Route::post('/owner/camel-workers', [CamelWorkerController::class, 'getWorkersByOwnerApi']);
    Route::post('/owner/training-sessions', [TrainingSessionController::class, 'getSessionsByOwnerApi']);
    Route::post('/owner/training-session/delete', [TrainingSessionController::class, 'deleteSessionApi']);
    Route::post('/training-session/delete', [TrainingSessionController::class, 'deleteSessionApi']);
    Route::post('/owner/dashboard-stats', [TrainingSessionController::class, 'getOwnerDashboardStatsApi']);
    Route::post('/worker/training-sessions', [TrainingSessionController::class, 'getSessionsByWorkerApi']);
    Route::post('/owner/subscriptions', [UserSubscriptionController::class, 'getOwnerSubscriptionsApi']);
    Route::post('/owner/subscribe', [UserSubscriptionController::class, 'subscribeOwnerApi']);
    Route::post('/owner/subscribe/trial', [UserSubscriptionController::class, 'subscribeTrialOwnerApi']);
    Route::post('/subscription/activation-config', [\App\Http\Controllers\SubscriptionActivationController::class, 'getActivationConfigApi']);
    Route::post('/owner/subscription/redeem-code', [\App\Http\Controllers\SubscriptionActivationController::class, 'redeemCodeApi']);
    Route::post('/owner/subscription/invoices', [\App\Http\Controllers\SubscriptionActivationController::class, 'getOwnerInvoicesApi']);
    Route::post('/training-session/start', [TrainingSessionController::class, 'startSessionApi']);
    Route::post('/training-session/end', [TrainingSessionController::class, 'endSessionApi']);
    Route::post('/training-session/sync-offline-session', [TrainingSessionController::class, 'syncOfflineSessionApi']);
    Route::post('/training-session/go-online', [TrainingSessionController::class, 'goOnlineSessionApi']);
    Route::post('/training-session/update-status', [TrainingSessionController::class, 'updateStatusApi']);
    Route::post('/training-session/worker-app-closed', [TrainingSessionController::class, 'workerAppClosedApi']);
    Route::post('/training-session/details', [TrainingSessionController::class, 'getSessionDetailsApi']);
    Route::post('/subscription-plans', [SubscriptionPlanController::class, 'getPlansApi']);
    Route::post('/worker/login', [CamelWorkerController::class, 'loginWorkerApi']);
    Route::post('/worker/heartbeat', [CamelWorkerController::class, 'heartbeatWorkerApi']);
    Route::post('/worker/update-status', [CamelWorkerController::class, 'updateStatusWorkerApi']);
    Route::post('/worker/logout', [CamelWorkerController::class, 'logoutWorkerApi']);
    Route::post('/sub-user/login', [SubUserController::class, 'loginSubUserApi']);


    Route::post('/login/email',[UserController::class,'loginApi']);


Route::post('/register/email',[UserController::class,'registerApi']);

        Route::post('/check/phone',[UserController::class,'checkPhoneNumberExist']);




// Route::post('/login',[UserController::class,'loginApi']);


// Route::post('/register',[UserController::class,'registerApi']);

Route::get('/categories',[CategoryController::class,'getCategoryApi']);
Route::get('/question/{id}',[QuestionController::class,'getQuestionApi']);

// Route::get('/categories',[CategoryController::class,'getCategoryApi'])->middleware('auth:sanctum');


Route::get('/question/{id}',[QuestionController::class,'getQuestionApi']);


Route::get('/answer/{id}',[QuestionController::class,'getQuestionAnswerApi']);




Route::post('/news',[NewsController::class,'getNewsApi']);

Route::post('/sliders',[SliderController::class,'getSlidersApi']);




//
Route::post('/festivals',[FestivalController::class,'getFestivalsApi']);




// {
//   "type": "current",
//   "limit": "1"
// }

// {
//   "type": "upcoming",
//   "limit": 5
// }

// {
//   "type": "ended"
// }

// {
//   "type": "all"
// }
///




Route::post('/live/broadcast',[LiveBroadcastController::class,'getLiveBroadcastApi']);


Route::post('/all/sponsor',[SponsorController::class,'getAllsponsorApi']);


Route::post('/prizes',[PrizeController::class,'getPrizeApi']);



Route::post('/get/rounds',[RoundController::class,'getRoundsDatesApi']);

Route::post('/get/rounds/by/date',[RoundController::class,'getRoundsByDateApi']);
Route::post('/get/one/round/by/date',[RoundController::class,'getRoundsByDateAndRoundIdApi']);




Route::post('/get/camel/participations',[RoundController::class,'getCamelParticipationsApi']);


Route::post('/add/nomination/user',[NominationController::class,'addNominationUserAPI']);

Route::post('/check/nomination',[NominationController::class,'checkNominationApi']);

Route::post('/get/user/nomination',[NominationController::class,'getUserNominationsApi']);



Route::post('/get/festivals/points/nomination',[NominationController::class,'getUserFestivalsWithPoints']);


Route::post('get/festival/leaderboard',[NominationController::class,'getFestivalLeaderboard']);
Route::post('get/user/info/nomination',[NominationController::class,'getUserInfoNomination']);


Route::post('get/festival/leaderboard/lazy',[NominationController::class,'getFestivalLeaderboardLazy']);


Route::post('get/user/winning/festivals',[NominationController::class,'getUserWinningFestivals']);






Route::post('/get/festival/point',[FestivalPointController::class,'getFestivalPoints']);






// After getting api key

// Route::post('/create-post', [PostController::class, 'storeNewPostApi'])->middleware('auth:sanctum');


// Route::post('/upload-image/{user_id}', [UserController::class, 'uploadImageApi']);

Route::post('/upload-image', [UserController::class, 'uploadImageApi']);

Route::post('/upload-image-group', [UserController::class, 'uploadImageForGroupApi']);


Route::post('/upload-image/{id}',[UserController::class,'uploadUpadteImageApi']);



Route::post('/edit/user',[UserController::class,'editUserApi']);

// Sava Game
Route::post('/save/game',[GameController::class,'saveGameApi']);
Route::post('/save/team',[GameController::class,'saveTeamGameApi']);

Route::post('/save/category',[GameController::class,'saveGameCatesApi']);

Route::post('/save/questions/register',[GameController::class,'saveGameQuetionApi']);
// Route::post('/save/game/question',[GameController::class,'saveGameApi']);



/// get Gammes
Route::get('/games/by/{id}',[GameController::class,'getGamesByUserId']);


/// get user by email

Route::get('/user/by/{email}',[UserController::class,'getUserByEmail']);

Route::post('/edit/user/password',[UserController::class,'editUserPasswordApi']);



Route::post('/update/user/games/number',[UserController::class,'updateUserGamesNumber']);


Route::post('/delete/user',[UserController::class,'deleteUserApi']);


Route::get('/setting/app/{id}',[AppVersionController::class,'getSettingApp']);


Route::get('/get/price',[PriceController::class,'getAllPrice']);


Route::post('/get/coupon',[CouponController::class,'getCouponByNameApi']);


Route::get('/get/sponsor',[SponsorController::class,'getSponsor']);


Route::post('/update/token',[NotificationForAppController::class,'updateTokenApi']);

Route::post('/get/notification',[NotificationForAppController::class,'getNotificationApiForUser']);

Route::post('/update/notification/userView',[NotificationForAppController::class,'UpdateNotificationUserView']);


Route::post('/create-group', [GroubController::class, 'createGroup']);
Route::post('/join-group', [GroubController::class, 'joinGroup']);
Route::post('/my-groups', [GroubController::class, 'myGroups']);
Route::post('/my-created-groups', [GroubController::class, 'myCreatedGroups']);

Route::post('/edit-group', [GroubController::class, 'editGroupApi']);

Route::post('/group-details', [GroubController::class, 'groubDetailsApi']);


Route::post('/get-group-by-code', [GroubController::class, 'getGroupByCode']);
// Route::post('/update-group-status', [GroubController::class, 'updateGroupStatus']);
Route::post('/change-group-status', [GroubController::class, 'changeGroupStatusApi']);
Route::post('/remove-group-member', [GroubController::class, 'removeMemberApi']);



Route::post('/add-user-double-point-usages', [FestivalController::class, 'addUserDoublePointUsagesApi']);



Route::post('/get-user-double-points-remaining', [FestivalController::class, 'getUserDoublePointsRemainingApi']);

// بوابة إرسال رسائل الواتساب والـ OTP (WhatsApp Gateway REST API)
Route::match(['get', 'post'], '/whatsapp/send', [\App\Http\Controllers\Api\WhatsAppApiController::class, 'send']);
Route::get('/whatsapp/status', [\App\Http\Controllers\Api\WhatsAppApiController::class, 'status']);
Route::post('/whatsapp/send-otp', [\App\Http\Controllers\Api\WhatsAppApiController::class, 'sendOtp'])->middleware('throttle:15,1');




// PostMan URL for V1 remote : https://chraimba.net/admin-dashboard/public

// ------------------ New API v2 ------------------
Route::prefix('v2')->group(function () {

    Route::get('/user', function (Request $request) {
        return $request->user();
    })->middleware('auth:sanctum');

    Route::post('/login',[UserController::class,'loginApiV2']);
    Route::post('/register',[UserController::class,'registerApiV2']);

        Route::post('/check/phone',[UserController::class,'checkPhoneNumberExist']);



    Route::get('/categories',[CategoryController::class,'getCategoryApi']);
    Route::get('/question/{id}',[QuestionController::class,'getQuestionApi']);
    Route::get('/answer/{id}',[QuestionController::class,'getQuestionAnswerApi']);

    Route::post('/upload-image', [UserController::class, 'uploadImageApi']);
    Route::post('/upload-image/{id}',[UserController::class,'uploadUpadteImageApi']);

    Route::post('/edit/user',[UserController::class,'editUserApi']);

    // Save Game
    Route::post('/save/game',[GameController::class,'saveGameApi']);
    Route::post('/save/team',[GameController::class,'saveTeamGameApi']);
    Route::post('/save/category',[GameController::class,'saveGameCatesApi']);
    Route::post('/save/questions/register',[GameController::class,'saveGameQuetionApi']);

    // Get Games
    Route::get('/games/by/{id}',[GameController::class,'getGamesByUserId']);

    // Get user by email
    Route::get('/user/by/{email}',[UserController::class,'getUserByEmail']);

    Route::post('/edit/user/password',[UserController::class,'editUserPasswordApi']);
    Route::post('/update/user/games/number',[UserController::class,'updateUserGamesNumber']);
    Route::post('/delete/user',[UserController::class,'deleteUserApi']);

    Route::get('/setting/app/{id}',[AppVersionController::class,'getSettingApp']);
    Route::get('/get/price',[PriceController::class,'getAllPrice']);
    Route::post('/get/coupon',[CouponController::class,'getCouponByNameApi']);
    Route::get('/get/sponsor',[SponsorController::class,'getSponsor']);
});

