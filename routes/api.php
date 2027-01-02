<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\TargetController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\HomeController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\ResponseController;


Route::prefix('v1')->group(function () { 

    Route::post('/sign-in', [AuthController::class, 'signIn']);
    Route::post('/sign-up', [AuthController::class, 'signUp']);
    Route::post('/forgot-password',[AuthController::class,'forgotPassword'])->middleware('throttle:10,1');
    Route::post('/verify-otp',[AuthController::class,'verifyOtp'])->middleware('throttle:10,1');
    Route::post('/reset-password',[AuthController::class,'resetPassword'])->middleware('throttle:10,1');
    Route::post('/check-email', [AuthController::class, 'checkEmail']);	

    Route::middleware('auth:api')->group(function () {
        Route::prefix('teams')->group(function () {
            Route::get('/', [TeamController::class, 'index']);
            Route::post('/', [TeamController::class, 'store']);
            Route::post('{team}/update', [TeamController::class, 'update']);
            Route::post('{team}/delete', [TeamController::class, 'destroy']);
            Route::delete('{team}', [TeamController::class, 'destroy']);
            Route::get('{team}/activity', [TeamController::class, 'activity']);
            Route::get('{team}/responses/{response}/recording', [\App\Services\TeamActivity::class, 'recording'])
                ->name('api.teams.recording');
        });
        Route::post('/device/register', [\App\Http\Controllers\DeviceController::class, 'register']);
        Route::post('/device/unregister', [\App\Http\Controllers\DeviceController::class, 'unregister']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/refresh', [AuthController::class, 'refresh']);
        Route::get('/user', [AuthController::class, 'user']);
		Route::post('/update-profile', [AuthController::class, 'updateProfile']);
		Route::put('/users/{id}/change-status', [AuthController::class, 'changeStatus'])->middleware('super-admin');
        
        Route::post('/sidebar', [ApiController::class, 'getSidebar']);

		Route::post('/store-device-token', [AuthController::class, 'storeDeviceId']);
		Route::get('heartbeat', [ApiController::class, 'presence']);
		Route::post('heartbeat', [ApiController::class, 'heartbeat']);  
		
		
		//routes for projects
		Route::get('projects', [ProjectController::class, 'getProjects']);
		Route::get('projects/{id}', [ProjectController::class, 'showProject']);
		Route::get('projects/{id}/documents/{document}', [ProjectController::class, 'download'])
			->whereIn('document', ['brochure', 'price_list'])->name('api.projects.document');
		Route::prefix('projects')->middleware('super-admin')->group(function () {
			Route::post('/', [ProjectController::class, 'storeProject']);
			Route::patch('{id}', [ProjectController::class, 'updateProject']);
			Route::delete('{id}', [ProjectController::class, 'destroyProject']);
			Route::post('{id}/change-status', [ProjectController::class, 'changeStatus']);
		});
		
		//route for notifications
		Route::prefix('notifications')->group(function () {

			Route::get('/', [ApiController::class, 'getNotifications']);
			Route::patch('/read/{id}', [ApiController::class, 'markAsRead']);
			Route::delete('/{id}', [ApiController::class, 'deleteNotification']);
			Route::delete('/', [ApiController::class, 'clearAllNotifications']);
			Route::get('/count', [ApiController::class, 'notificationCount']);
		}); 
		
		//routes for targets
		Route::prefix('targets')->group(function () {
			Route::get('/', [TargetController::class, 'getTargets']);
			Route::post('/', [TargetController::class, 'createTarget']);
			Route::get('/{id}', [TargetController::class, 'show']);
			Route::post('/{id}', [TargetController::class, 'update']);
			Route::delete('/{id}', [TargetController::class, 'destroy']);
		});
		
		Route::middleware('api-lead-permission:view.lead')->group(function () {
			Route::get('/home', HomeController::class)->name('api.home');
			Route::get('/get-leads', [LeadController::class, 'getLeads']);
			Route::get('/leads', [LeadController::class, 'getLeads']);
			Route::get('/leads/{id}', [LeadController::class, 'getSingleLead']);
			Route::get('/followup-leads', [LeadController::class, 'getFollowUp']);
			Route::get('/due_followup_leads', [LeadController::class, 'getDueFollowUpLeads']);

			Route::get('/weekly-visit-target', [LeadController::class, 'weeklyVisitTarget']);
			Route::get('/weekly-booking-target', [LeadController::class, 'weeklyBookingTarget']);
			Route::get('/performance-ranking', [LeadController::class, 'performanceRanking']);
			//Route::get('/followup-ranking', [LeadController::class, 'followUpRanking']);
			Route::get('/pipeline-health', [LeadController::class, 'pipelineHealth']);
			Route::get('/counts', [LeadController::class, 'dashboardCards']);
			Route::get('/timeline/{leadId}', [EventController::class, 'getTimeline']);

			Route::get('/leads/{leadId}/comments', [EventController::class, 'getComments']);
			Route::get('/leads/{leadId}/follow-ups', [EventController::class, 'getFollowUps']);
			Route::get('/leads/{leadId}/calls', [EventController::class, 'getCalls']);
		});

		Route::middleware('api-lead-permission:edit.lead')->group(function () {
			Route::post('/leads/update-lead-status/{id}', [LeadController::class, 'updateLeadStatus']);
			Route::post('/shuffle-leads', [LeadController::class, 'shuffleLeads']);
			Route::post('/leads/{leadId}/comments', [EventController::class, 'addComment']);
			Route::post('/leads/{leadId}/calls', [EventController::class, 'addCall']);
		});

		Route::middleware('api-lead-permission:create.lead')->group(function () {
			Route::get('/users', [ApiController::class, 'getUsers']);
			Route::post('/create-lead', [LeadController::class, 'createNewLead']);
			Route::post('/leads/import', [ResponseController::class, 'import']);
		});

		Route::get('/responses', [ResponseController::class, 'getResponses']); 

        Route::get('/sub-responses/{responseId}', [ResponseController::class, 'getSubResponses']);
    }); 
    
	Route::prefix('leads')->group( function () {
		Route::POST('store', [LeadController::class, 'storeLead']);
		
	});
	
	Route::middleware('auth:api')->group(function () {
	    Route::post('/leads/{leadId}/assign', [LeadController::class, 'assignLead'])->whereNumber('leadId');
	    Route::post('/assign-lead', [LeadController::class, 'assignLead']);
	});

	Route::middleware(['auth:api', 'super-admin'])->group(function () {
		Route::get('/call-stats', [EventController::class, 'getCallStats']);
        
        Route::post('/users', [ApiController::class, 'createUser']);
        Route::get('/users/{id}', [ApiController::class, 'getUser']);
        Route::post('/users/{id}', [ApiController::class, 'updateUser']);
        Route::delete('/users/{id}', [ApiController::class, 'deleteUser']);
		Route::get('/all-users', [ApiController::class, 'getAllUsers']);
    });
	
	Route::get('/roles', [ApiController::class, 'getRoles']);
	Route::get('/lead-options', [LeadController::class, 'getLeadOptions']);
	Route::get('/status-list', [LeadController::class, 'getStatusList']); 
	Route::get('/lead-source', [LeadController::class, 'getLeadSourceList']);
	Route::get('/deactivate-list', [LeadController::class, 'getDeactivateList']);
	Route::get('/trigger-reminder', [LeadController::class, 'triggerReminder']);
	Route::get('/inventory-list', [ProjectController::class, 'getInventoryList']);
	Route::get('/visit-status-options', [LeadController::class, 'getVisitStatusOptions']);
	
	Route::get('/maintenance-mode', [SettingController::class, 'maintenanceMode']);
});

// The same chat service is available to the React Native app via JWT.
Route::middleware('auth:api')->prefix('v1/chat')->group(function () {
    require __DIR__.'/chat.php';
});
