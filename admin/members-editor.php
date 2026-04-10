<?php
$pageTitle = 'Members';
$pageHeading = 'Members';
$pageDesc = 'View registered members and their newsletter subscription status.';
$activeTab = 'members';
$pageScripts = ['members-editor.js'];

$pageContent = function () {
?>
        <section class="members-panel">
            <div class="members-toolbar">
                <input id="members-search" type="search" placeholder="Search by email...">
                <span id="members-count"></span>
            </div>

            <div class="members-table-wrapper">
                <table class="members-table" id="members-table">
                    <thead>
                        <tr>
                            <th class="sortable" data-sort="email">Email <span class="sort-arrow"></span></th>
                            <th class="sortable" data-sort="newsletter">Newsletter <span class="sort-arrow"></span></th>
                            <th class="sortable" data-sort="created_at">Registered <span class="sort-arrow"></span></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="members-body"></tbody>
                </table>
            </div>

        </section>
<?php };

require __DIR__ . '/includes/layout.php';
