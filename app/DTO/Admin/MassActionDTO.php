<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\DTO\Admin;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MassActionDTO
{
    public string $action;

    public array $ids = [];

    public ?string $question = null;

    public ?string $response = null;

    public $callback;

    public string $translate;

    public function __construct(string $action, string $translate, callable $callback, ?string $question = null)
    {
        $this->action = $action;
        $this->callback = $callback;
        $this->question = $question;
        $this->translate = $translate;
    }

    public function execute(string $model)
    {
        $success = [];
        $errors = [];
        foreach ($this->ids as $id) {
            $item = $model::find($id);
            if ($item == null) {
                continue;
            }
            try {
                $result = call_user_func_array($this->callback, [$item, $this->response]);
                if ($result instanceof ServiceStateChangeDTO && ! $result->success) {
                    $errors[$item->id] = $this->reason($result->message);
                } elseif ($result === false) {
                    $errors[$item->id] = $this->reason(null);
                } else {
                    $success[$item->id] = 'Success';
                }
            } catch (HttpExceptionInterface $e) {
                $errors[$item->id] = $this->reason($e->getMessage());
            } catch (\Exception $e) {
                $errors[$item->id] = report_failure($e) ?? __('global.unexpected_error');
            }
        }

        return [$success, $errors];
    }

    private function reason(?string $message): string
    {
        return filled($message) ? $message : __('admin.flash.mass_action_unknown_reason');
    }

    public function setResponse(array $ids, ?string $response = null): void
    {
        $this->ids = $ids;
        $this->response = $response;
    }
}
