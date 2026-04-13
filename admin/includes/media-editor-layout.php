<!-- Shared media editor layout: sidebar browser + detail/preview panel.
     Expects $mediaType (e.g. "files", "images") and $emptyMessage to be set. -->
        <div class="images-layout">
            <aside class="images-sidebar" id="<?= htmlspecialchars($mediaType, ENT_QUOTES, 'UTF-8') ?>-browser-container">
            </aside>

            <section class="images-preview">
                <div id="<?= htmlspecialchars($mediaType, ENT_QUOTES, 'UTF-8') ?>-info" class="images-info" hidden>
                    <strong id="<?= htmlspecialchars($mediaType, ENT_QUOTES, 'UTF-8') ?>-info-name"></strong>
                    <span id="<?= htmlspecialchars($mediaType, ENT_QUOTES, 'UTF-8') ?>-info-size"></span>
                    <code id="<?= htmlspecialchars($mediaType, ENT_QUOTES, 'UTF-8') ?>-info-path" class="images-info-path"></code>
                </div>
                <div id="<?= htmlspecialchars($mediaType, ENT_QUOTES, 'UTF-8') ?>-preview-area" class="images-preview-area">
                    <p class="images-preview-empty"><?= htmlspecialchars($emptyMessage, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </section>
        </div>
