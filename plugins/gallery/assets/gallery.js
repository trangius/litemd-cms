// Gallery viewer.
// Opens gallery images in a fullscreen carousel.

(function () {
    "use strict";

    var viewer = null;
    var slides = [];
    var currentIndex = 0;

    // Build the viewer overlay.
    function buildViewer(images) {
        // Remove the old viewer first.
        if (viewer) viewer.remove();

        viewer = document.createElement("div");
        viewer.className = "gallery-viewer";

        // Add the close button.
        var closeBtn = document.createElement("button");
        closeBtn.className = "gallery-viewer-close";
        closeBtn.innerHTML = "&times;";
        closeBtn.setAttribute("aria-label", "Close gallery");
        closeBtn.addEventListener("click", closeViewer);
        viewer.appendChild(closeBtn);

        // Add the previous button.
        var prevBtn = document.createElement("button");
        prevBtn.className = "gallery-viewer-prev";
        prevBtn.setAttribute("aria-label", "Previous image");
        prevBtn.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M15 4l-8 8 8 8"/></svg>';
        prevBtn.addEventListener("click", function () {
            showSlide(currentIndex - 1);
        });
        viewer.appendChild(prevBtn);

        // Add the next button.
        var nextBtn = document.createElement("button");
        nextBtn.className = "gallery-viewer-next";
        nextBtn.setAttribute("aria-label", "Next image");
        nextBtn.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M9 4l8 8-8 8"/></svg>';
        nextBtn.addEventListener("click", function () {
            showSlide(currentIndex + 1);
        });
        viewer.appendChild(nextBtn);

        // Build one slide per image.
        slides = [];
        images.forEach(function (img) {
            var slide = document.createElement("div");
            slide.className = "gallery-viewer-slide";

            // Keep the image inside its own wrapper.
            var imgWrap = document.createElement("div");
            imgWrap.className = "gallery-viewer-imgwrap";
            var imgEl = document.createElement("img");
            imgEl.src = img.src;
            imgEl.alt = img.description || "";
            imgWrap.appendChild(imgEl);
            slide.appendChild(imgWrap);

            // Add the caption below the image.
            if (img.description) {
                var caption = document.createElement("div");
                caption.className = "gallery-viewer-caption";
                caption.textContent = img.description;
                slide.appendChild(caption);
            }

            viewer.appendChild(slide);
            slides.push(slide);
        });

        document.body.appendChild(viewer);
    }

    // Show one slide.
    function showSlide(index) {
        if (slides.length === 0) return;

        // Wrap around at the ends.
        if (index < 0) index = slides.length - 1;
        if (index >= slides.length) index = 0;

        // Hide the old slide and show the new one.
        slides.forEach(function (s) { s.classList.remove("is-active"); });
        slides[index].classList.add("is-active");
        currentIndex = index;

        setViewerHeight();
    }

    // Resize slides to the current window height.
    function setViewerHeight() {
        var windowHeight = window.innerHeight;

        slides.forEach(function (slide) {
            slide.style.height = windowHeight + "px";

            var caption = slide.querySelector(".gallery-viewer-caption");
            var imgWrap = slide.querySelector(".gallery-viewer-imgwrap");
            if (imgWrap) {
                var captionHeight = caption ? caption.offsetHeight : 0;
                imgWrap.style.height = (windowHeight - captionHeight) + "px";
            }
        });
    }

    // Open the viewer.
    function openViewer(index) {
        if (!viewer) return;
        viewer.classList.add("is-open");
        document.body.style.overflow = "hidden";
        showSlide(index);
    }

    // Close the viewer.
    function closeViewer() {
        if (!viewer) return;
        viewer.classList.remove("is-open");
        document.body.style.overflow = "";
    }

    // Handle keyboard navigation.
    function onKeydown(e) {
        if (!viewer || !viewer.classList.contains("is-open")) return;

        if (e.key === "ArrowRight") {
            showSlide(currentIndex + 1);
        } else if (e.key === "ArrowLeft") {
            showSlide(currentIndex - 1);
        } else if (e.key === "Escape") {
            closeViewer();
        }
    }

    // Track touch gestures for swipe navigation.
    var touchstartX = 0;
    var touchstartY = 0;
    var touchendX = 0;
    var touchendY = 0;
    var numTouches = 0;

    function onTouchstart(e) {
        if (!viewer || !viewer.classList.contains("is-open")) return;
        touchstartX = e.touches[0].screenX;
        touchstartY = e.touches[0].screenY;
        numTouches++;
    }

    function onTouchend(e) {
        if (!viewer || !viewer.classList.contains("is-open")) return;
        touchendX = e.changedTouches[0].screenX;
        touchendY = e.changedTouches[0].screenY;
        if (numTouches === 1) handleGesture();
        if (e.touches.length === 0) numTouches = 0;
    }

    // Only react to horizontal swipes.
    function handleGesture() {
        var absDistanceX = Math.abs(touchendX - touchstartX);
        var absDistanceY = Math.abs(touchendY - touchstartY);

        if (absDistanceX > absDistanceY) {
            if (touchendX < touchstartX) {
                showSlide(currentIndex + 1);
            } else if (touchendX > touchstartX) {
                showSlide(currentIndex - 1);
            }
        }
    }

    // Update sizes when the window changes.
    function onResize() {
        if (viewer && viewer.classList.contains("is-open")) {
            setViewerHeight();
        }
    }

    // Find galleries and wire up clicks.
    function init() {
        var galleries = document.querySelectorAll(".litemd-gallery");
        if (galleries.length === 0) return;

        // Add global listeners once.
        document.addEventListener("keydown", onKeydown);
        document.addEventListener("touchstart", onTouchstart, false);
        document.addEventListener("touchend", onTouchend, false);
        window.addEventListener("resize", onResize);

        galleries.forEach(function (gallery) {
            var items = gallery.querySelectorAll(".litemd-gallery-item");

            // Collect image data.
            var images = [];
            items.forEach(function (item) {
                var img = item.querySelector("img");
                if (!img) return;
                images.push({
                    src: img.src,
                    description: img.alt || "",
                });
            });

            // Open the viewer from the clicked thumbnail.
            items.forEach(function (item, i) {
                item.addEventListener("click", function () {
                    buildViewer(images);
                    openViewer(i);
                });
            });
        });
    }

    // Start when the DOM is ready.
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
