<?php

namespace App\Enums;

/** Granted per role (Admin > Roles) and per member (Users > Edit). Admin always has all. */
enum Permission: string
{
    case ManageUsers = 'manage_users';
    case ManageClients = 'manage_clients';
    case ManageCalendars = 'manage_calendars';
    case ApproveCalendar = 'approve_calendar';
    case AssignTasks = 'assign_tasks';
    case ApproveContent = 'approve_content';
    case PublishContent = 'publish_content';
    case ViewAllTasks = 'view_all_tasks';
    case UploadAnyContent = 'upload_any_content';
    case ViewPrices = 'view_prices';
    case WhatsAppChat = 'whatsapp_chat';
    case QuickPost = 'quick_post';
    case CrmAccess = 'crm_access'; // own leads; managing all leads (assign, import, Won) is Admin only
    case SalesEmail = 'sales_email'; // the shared sales@ mailbox (Sales > Email)

    public function label(): string
    {
        return match ($this) {
            self::ManageUsers => 'Manage users',
            self::ManageClients => 'Manage clients (brands)',
            self::ManageCalendars => 'Create / edit / submit content calendars',
            self::ApproveCalendar => 'Approve calendars (before the Customer)',
            self::AssignTasks => 'Assign tasks',
            self::ApproveContent => 'Approve content (appear in the Approver list)',
            self::PublishContent => 'Mark content Scheduled / Published',
            self::ViewAllTasks => 'View all tasks, approvals and points',
            self::UploadAnyContent => 'Upload content on any task',
            self::ViewPrices => 'See package prices',
            self::WhatsAppChat => 'WhatsApp inbox (chat with clients on the company number; a Sales Executive sees only their own leads\' chats)',
            self::QuickPost => 'Quick post: upload and publish without a calendar or Customer approval',
            self::CrmAccess => 'CRM: work on own leads (add, update, follow-ups)',
            self::SalesEmail => 'Sales email (the shared sales@ inbox: read, reply, new email)',
        };
    }

    /** Initial defaults (same as the previously hard-coded behaviour) */
    public static function defaults(): array
    {
        return [
            Role::Manager->value => [self::ManageClients, self::ManageCalendars, self::ApproveCalendar, self::AssignTasks, self::PublishContent, self::ViewAllTasks, self::UploadAnyContent, self::ViewPrices, self::WhatsAppChat],
            Role::SocialMediaManager->value => [self::ManageCalendars, self::AssignTasks, self::ApproveContent, self::PublishContent, self::ViewAllTasks],
            Role::GraphicDesigner->value => [],
            Role::VideoEditor->value => [],
            Role::SalesExecutive->value => [self::CrmAccess],
        ];
    }

    /**
     * Permissions a role can have at all (Roles page, Users > Edit, and checked in User::hasPermission).
     * Null = no limit. A Sales Executive only gets the CRM and the WhatsApp inbox (own leads): never content, clients or settings.
     */
    public static function allowedFor(?Role $role): ?array
    {
        return $role === Role::SalesExecutive ? [self::CrmAccess, self::WhatsAppChat, self::SalesEmail] : null; // WhatsApp: only their own leads' chats
    }

    public function allowedForRole(?Role $role): bool
    {
        $allowed = self::allowedFor($role);

        return $allowed === null || in_array($this, $allowed, true);
    }
}
