@if ($node['folders'] || $node['files'])
    <ul class="flex flex-col">
        @foreach ($node['folders'] as $name => $folder)
            <li class="flex flex-col">
                <span class="inline-flex items-center gap-x-2 py-3 px-4 text-sm font-medium bg-white border border-gray-200 text-gray-800 -mt-px dark:bg-gray-800 dark:border-gray-700 dark:text-white">
                    <i class="bi bi-folder2-open" aria-hidden="true"></i> {{ $name }}
                </span>
                <div class="ps-4">
                    @include('admin.dashboard.history.tree', ['node' => $folder])
                </div>
            </li>
        @endforeach
        @foreach ($node['files'] as $file)
            <li class="flex flex-col">
                <a href="?l={{ \Illuminate\Support\Facades\Crypt::encryptString($file['path']) }}" @if ($current_path === $file['path']) aria-current="page" @endif
                   class="inline-flex items-center gap-x-2 py-3 px-4 text-sm bg-white border border-gray-200 -mt-px dark:bg-gray-800 dark:border-gray-700 text-gray-800 dark:text-white @if ($current_path === $file['path']) font-semibold border-s-4 border-s-gray-800 dark:border-s-white @else font-medium @endif">
                    <i class="bi bi-file-earmark" aria-hidden="true"></i> {{ $file['name'] }}
                </a>
            </li>
        @endforeach
    </ul>
@endif
