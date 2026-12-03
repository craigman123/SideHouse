@php
    $announcementRoutePrefix = auth()->user()->role === 'owner' ? 'owner' : 'admin';
    $announcementIconKeys = \App\Models\Announcement::ICON_KEYS;
@endphp

<div class="announcements-page">
    <div id="flash-data" data-success="{{ session('success') }}"></div>

    <div class="panel">
        <div class="panel-header">
            <p class="modal-text">
                Announcements send a notification to every registered user's bell. Absolute announcements also appear on the customer dashboard during their active dates.
            </p>
            <button type="button" class="btn btn-filter" id="openAnnouncementModal">
                New Announcement
            </button>
        </div>
    </div>

    <div class="modal-overlay" id="announcementModal">
        <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="announcementModalTitle">
            <div class="modal-header">
                <h2 id="announcementModalTitle">New Announcement</h2>
                <button type="button" class="modal-close btn-ghost-danger" id="closeAnnouncementModal" aria-label="Close">&times;</button>
            </div>

            <p class="modal-text announcement-intro">
                The bell notification is sent immediately. Absolute dashboard visibility follows its active dates and manual on/off setting.
            </p>

            <form id="announcementForm" data-store-url="{{ route($announcementRoutePrefix.'.announcements.store') }}">
                @csrf

                <div class="filter-group announcement-field">
                    <label for="title">Title</label>
                    <input type="text" id="title" name="title" maxlength="150" required
                           placeholder="e.g. Court closed this Saturday">
                    <p id="titleError" class="announcement-field-error" hidden></p>
                </div>

                <div class="filter-group announcement-field">
                    <label for="body">Message</label>
                    <textarea id="body" name="body" maxlength="2000" rows="5" required
                              placeholder="What do your users need to know?"></textarea>
                    <p id="bodyError" class="announcement-field-error" hidden></p>
                </div>

                <div class="filter-group announcement-field">
                    <label for="announcementType">Type</label>
                    <select id="announcementType" name="type" required>
                        <option value="minimal">Minimal</option>
                        <option value="absolute">Absolute (dashboard ad)</option>
                    </select>
                    <p id="typeError" class="announcement-field-error" hidden></p>
                </div>

                <div class="announcement-absolute-fields" id="absoluteAnnouncementFields" hidden>
                    <div class="filter-group announcement-field">
                        <label for="announcementIcon">Dashboard icon</label>
                        <select id="announcementIcon" name="icon" data-required-for-absolute>
                            @foreach ($announcementIconKeys as $iconKey)
                                <option value="{{ $iconKey }}">{{ ucwords(str_replace('-', ' ', $iconKey)) }}</option>
                            @endforeach
                        </select>
                        <p id="iconError" class="announcement-field-error" hidden></p>
                    </div>

                    <div class="announcement-date-fields">
                        <div class="filter-group announcement-field">
                            <label for="announcementStartDate">Start date</label>
                            <input type="date" id="announcementStartDate" name="start_date" data-required-for-absolute>
                            <p id="startDateError" class="announcement-field-error" hidden></p>
                        </div>
                        <div class="filter-group announcement-field">
                            <label for="announcementEndDate">End date</label>
                            <input type="date" id="announcementEndDate" name="end_date" data-required-for-absolute>
                            <p id="endDateError" class="announcement-field-error" hidden></p>
                        </div>
                    </div>

                    <div class="filter-group announcement-field">
                        <label for="announcementActive">Dashboard status</label>
                        <select id="announcementActive" name="is_active">
                            <option value="1" selected>On</option>
                            <option value="0">Off</option>
                        </select>
                        <p id="activeError" class="announcement-field-error" hidden></p>
                    </div>
                </div>

                <div class="announcement-form-actions">
                    <button type="submit" class="btn btn-filter" id="sendAnnouncementBtn">Send Announcement</button>
                    <button type="button" class="btn btn-ghost-danger" id="cancelAnnouncementModal">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal-overlay" id="confirmSendModal">
        <div class="modal-box modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="confirmAnnouncementTitle">
            <div class="modal-header">
                <h2 id="confirmAnnouncementTitle">Send this announcement?</h2>
            </div>

            <p class="modal-text announcement-confirm-copy">
                This sends a notification to every registered user immediately. The Absolute dashboard card follows its selected schedule and status.
            </p>

            <div class="announcement-confirm-actions">
                <button type="button" class="btn btn-ghost-danger" id="cancelSendConfirm">Cancel</button>
                <button type="button" class="btn btn-filter" id="confirmSendBtn">Send to All Users</button>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="confirmDeleteModal">
        <div class="modal-box modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="confirmDeleteTitle">
            <div class="modal-header">
                <h2 id="confirmDeleteTitle">Delete this announcement?</h2>
            </div>

            <p class="modal-text announcement-confirm-copy">
                This removes the dashboard card and the record from this list. It does not remove notifications already delivered to users' bells.
            </p>

            <div class="announcement-confirm-actions">
                <button type="button" class="btn btn-ghost-danger" id="cancelDeleteConfirm">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmDeleteBtn">Delete</button>
            </div>
        </div>
    </div>

    <div id="announcementsListWrap">
        @if ($announcements->isEmpty())
            <p class="modal-text" id="noAnnouncementsMsg">No announcements have been sent yet.</p>
        @else
            <table class="data-table" id="announcementsTable">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th>Title</th>
                        <th>Message</th>
                        <th>Dashboard schedule</th>
                        <th>Status</th>
                        <th>Sent</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="announcementsTableBody">
                    @foreach ($announcements as $announcement)
                        <tr data-announcement-id="{{ $announcement->id }}">
                            <td>{{ ucfirst($announcement->type) }}</td>
                            <td>{{ $announcement->title }}</td>
                            <td>{{ \Illuminate\Support\Str::limit($announcement->body, 80) }}</td>
                            <td>
                                @if ($announcement->type === 'absolute')
                                    {{ $announcement->start_date?->format('M d, Y') }} – {{ $announcement->end_date?->format('M d, Y') }}
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                @if ($announcement->type === 'absolute')
                                    <button
                                        type="button"
                                        class="announcement-active-toggle"
                                        data-toggle-url="{{ route($announcementRoutePrefix.'.announcements.active', $announcement) }}"
                                        data-is-active="{{ $announcement->is_active ? '1' : '0' }}"
                                        aria-pressed="{{ $announcement->is_active ? 'true' : 'false' }}"
                                    >{{ $announcement->is_active ? 'On' : 'Off' }}</button>
                                @else
                                    Sent
                                @endif
                            </td>
                            <td>{{ $announcement->created_at->format('M d, Y g:i A') }}</td>
                            <td>
                                <button
                                    type="button"
                                    class="row-delete-btn"
                                    data-delete-url="{{ route($announcementRoutePrefix.'.announcements.destroy', $announcement) }}"
                                    aria-label="Delete announcement"
                                >Delete</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="announcement-pagination">
                {{ $announcements->links() }}
            </div>
        @endif
    </div>

    <div class="toast-container" id="toastContainer"></div>
</div>
