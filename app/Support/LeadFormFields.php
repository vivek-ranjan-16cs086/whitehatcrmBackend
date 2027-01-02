<?php

namespace App\Support;

class LeadFormFields
{
    public const FIELDS = [
        'name' => ['Name', 'text'], 'phone' => ['Mobile', 'tel'], 'email' => ['Email', 'email'],
        'status' => ['Status', 'select'], 'deactivate_reason' => ['Deactivation reason', 'select'], 'type' => ['Lead type', 'select'],
        'source_website' => ['Lead source', 'select'],
        'assigned_to' => ['Assigned To', 'select'], 'project_name' => ['Project Name', 'text'],
        'visit_status' => ['Visit status', 'select'], 'visit_date' => ['Visit date and time', 'datetime-local'],
        'follow_up_date' => ['Follow-up date and time', 'datetime-local'],
        'inventory' => ['Inventory', 'select'],
        'budget_min' => ['Minimum budget', 'number'], 'budget_max' => ['Maximum budget', 'number'],
        'message' => ['Message', 'textarea'], 'notes' => ['Notes', 'textarea'],
    ];
}
