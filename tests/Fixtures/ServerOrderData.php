<?php

namespace Tests\Fixtures;

use App\Abstracts\AbstractProductData;
use App\DTO\Store\ProductDataDTO;

class ServerOrderData extends AbstractProductData
{
    protected array $parameters = ['hostname', 'password', 'root_password', 'slots'];

    public function validate(): array
    {
        return ['hostname' => 'required|string', 'password' => 'required|string|min:8', 'root_password' => 'nullable|string', 'slots' => 'nullable|array'];
    }

    public function render(ProductDataDTO $productDataDTO)
    {
        $data = $productDataDTO->data;

        return view('shared/input', ['name' => 'hostname', 'value' => $data['hostname'] ?? ''])->render()
            .view('shared/password', ['name' => 'password', 'value' => old('password', $data['password'] ?? null)])->render()
            .view('shared/password', ['name' => 'root_password', 'value' => old('root_password', $data['root_password'] ?? null)])->render()
            .view('shared/password', ['name' => 'slots[a][password]', 'value' => $data['slots']['a']['password'] ?? null])->render();
    }
}
