<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VaultDocument;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VaultDocumentController extends Controller
{
    public function index()
    {
        return $this->successResponse(
            VaultDocument::query()->with('file')->where('user_id', auth()->id())
                ->orderByRaw('expiry_date IS NULL, expiry_date')->get()
        );
    }

    public function store(Request $r)
    {
        return $this->successResponse(VaultDocument::create([...$this->data($r), 'user_id' => auth()->id()]), 'Document saved.', 201);
    }

    public function update(Request $r, int $id)
    {
        $doc = VaultDocument::where('user_id', auth()->id())->findOrFail($id);
        $doc->update($this->data($r, false));

        return $this->successResponse($doc, 'Document updated.');
    }

    public function destroy(int $id)
    {
        VaultDocument::where('user_id', auth()->id())->findOrFail($id)->delete();

        return $this->successResponse([], 'Document deleted.');
    }

    private function data(Request $r, bool $required = true): array
    {
        $userId = (int) auth()->id();

        return $r->validate([
            'name' => [$required ? 'required' : 'sometimes', 'string', 'max:160'],
            'type' => ['sometimes', 'in:passport,nid,license,visa,insurance,warranty,other'],
            'document_number' => ['nullable', 'string', 'max:100'],
            'issued_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date', Rule::when($r->filled('issued_date'), 'after_or_equal:issued_date')],
            'notes' => ['nullable', 'string', 'max:2000'],
            'file_manager_file_id' => ['nullable', 'integer', Rule::exists('file_manager_files', 'id')->where('user_id', $userId)],
        ]);
    }
}
