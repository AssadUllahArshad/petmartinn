<?php

namespace App\Livewire\Admin;

use App\Domain\Media\MediaService;
use App\Models\Media;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class MediaLibrary extends Component
{
    use WithFileUploads,WithPagination;

    public $file;

    public string $alt = '';

    public string $search = '';

    public array $metadata = [];

    public string $message = '';

    public function upload(MediaService $service): void
    {
        Gate::authorize('editor');
        $this->validate(['file' => 'required|file|max:5120', 'alt' => 'string|max:500']);
        $service->upload($this->file, $this->alt);
        $this->reset('file', 'alt');
        $this->message = 'Image uploaded.';
    }

    public function saveMetadata(string $id, MediaService $service): void
    {
        $service->update($id, $this->metadata[$id] ?? []);
        $this->message = 'Image metadata saved.';
    }

    public function delete(string $id, MediaService $service): void
    {
        $service->delete($id);
        unset($this->metadata[$id]);
        $this->message = 'Unused image deleted.';
    }

    public function render(): View
    {
        Gate::authorize('editor');
        $rows = Media::when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('filename', 'ilike', '%'.mb_substr($this->search, 0, 200).'%')->orWhere('alt', 'ilike', '%'.mb_substr($this->search, 0, 200).'%')))->orderByDesc('createdAt')->paginate(30);
        foreach ($rows as $row) {
            $this->metadata[$row->id] ??= ['alt' => $row->alt, 'title' => $row->title, 'caption' => $row->caption];
        }

        return view('livewire.admin.media-library', ['rows' => $rows]);
    }
}
