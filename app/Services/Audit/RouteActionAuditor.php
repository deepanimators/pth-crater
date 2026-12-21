<?php

namespace Crater\Services\Audit;

use Illuminate\Foundation\Http\Events\RequestHandled;

/**
 * Audits actions that are not plain model saves (backups, e-mails, exports, role changes) by watching
 * which controller action served a successful request. Keeps the controllers untouched.
 */
class RouteActionAuditor
{
    public function handle(RequestHandled $event): void
    {
        try {
            AuditFolder::flush();
            AuditService::drain();

            $request = $event->request;
            $response = $event->response;
            $route = $request->route();

            if (! $route || ! AuditService::enabled() || $response->getStatusCode() >= 400) {
                return;
            }

            $action = $route->getActionName();

            if (! is_string($action) || strpos($action, '\\') === false) {
                return;
            }

            [$class, $method] = array_pad(explode('@', $action, 2), 2, '__invoke');
            $short = class_basename($class);
            $companyId = $request->header('company');

            switch (true) {
                case $short === 'BackupsController' && $method === 'store':
                    $path = $this->json($response)['path'] ?? null;
                    AuditService::event('created', $companyId, 'Backup', $path ? basename($path) : null, 'Database backup created', null, ['path' => $path]);
                    break;

                case $short === 'BackupsController' && $method === 'destroy':
                    $path = (string) $request->query('path');
                    AuditService::event('deleted', $companyId, 'Backup', basename($path), 'Database backup deleted', ['path' => $path]);
                    break;

                case $short === 'DownloadBackupController':
                    $path = (string) $request->query('path');
                    AuditService::event('exported', $companyId, 'Backup', basename($path), 'Database backup downloaded', null, ['path' => $path]);
                    break;

                case in_array($short, ['SendInvoiceController', 'SendEstimateController', 'SendPaymentController'], true):
                    $this->sentEmail($route, $request, $companyId);
                    break;

                case $short === 'UsersController' && in_array($method, ['store', 'update'], true) && $request->has('companies'):
                    $this->roles($route, $request, $response, $method, $companyId);
                    break;

                case $short === 'MailConfigurationController' && $method === 'saveMailConfig':
                    AuditService::event('updated', $companyId, 'MailConfiguration', null, 'Mail configuration changed', null, $request->only([
                        'mail_driver', 'mail_host', 'mail_port', 'mail_encryption', 'from_mail', 'from_name',
                    ]), ['mail_configuration']);
                    break;

                case strpos($class, '\\Report\\') !== false || ($short === 'ReportsController' && strpos($class, '\\Accounting\\') !== false):
                    $this->reportExport($short, $method, $request, $response, $companyId);
                    break;
            }
        } catch (\Throwable $e) {
            // auditing must never affect the response
        } finally {
            AuditService::drain();
            AuditService::resetRequest();
        }
    }

    protected function sentEmail($route, $request, $companyId): void
    {
        foreach (['invoice', 'estimate', 'payment'] as $param) {
            $model = $route->parameter($param);

            if (is_object($model)) {
                $to = $request->input('to');
                AuditService::event(
                    'sent_email',
                    method_exists($model, 'getAttribute') && $model->getAttribute('company_id') ? $model->company_id : $companyId,
                    class_basename($model),
                    $model->getKey(),
                    AuditObserver::label($model),
                    null,
                    array_filter([
                        'to' => $to,
                        'cc' => $request->input('cc'),
                        'subject' => $request->input('subject'),
                    ], function ($v) {
                        return $v !== null && $v !== '';
                    }),
                    ['email']
                );

                return;
            }
        }
    }

    protected function roles($route, $request, $response, string $method, $companyId): void
    {
        $user = $route->parameter('user');
        $id = is_object($user) ? $user->getKey() : ($this->json($response)['data']['id'] ?? null);
        $name = is_object($user) ? $user->name : $request->input('name');

        $companies = collect($request->input('companies', []))->map(function ($c) {
            return ['id' => $c['id'] ?? null, 'role' => $c['role'] ?? null];
        })->all();

        AuditService::event($method === 'store' ? 'created' : 'updated', $companyId, 'User', $id, 'User '.$name, null, ['companies' => $companies], ['roles']);
    }

    protected function reportExport(string $short, string $method, $request, $response, $companyId): void
    {
        $type = strtolower((string) $response->headers->get('Content-Type'));
        $format = strtolower((string) $request->query('format', ''));

        if (strpos($type, 'pdf') === false && strpos($type, 'csv') === false && ! in_array($format, ['pdf', 'csv'], true)) {
            return;
        }

        AuditService::event('exported', $companyId, 'Report', null, 'Report '.preg_replace('/Controller$/', '', $short).' '.$method, null, $request->only([
            'from_date', 'to_date', 'as_of', 'format', 'account_id', 'report',
        ]), ['report']);
    }

    protected function json($response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
