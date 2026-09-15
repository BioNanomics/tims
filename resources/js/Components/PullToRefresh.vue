<script setup lang="ts">
import { ref, onMounted, onUnmounted } from 'vue';

const emit = defineEmits<{
    (e: 'refresh'): void;
}>();

const isPulling = ref(false);
const isRefreshing = ref(false);
const pullDistance = ref(0);
const startY = ref(0);
const threshold = 80; // Distance in pixels to trigger refresh
const minPullDistance = 30; // Minimum distance before showing visual feedback
const scrollTopTolerance = 5; // Allow small scroll offset to account for momentum scrolling

let touchStartY = 0;
let scrollElement: HTMLElement | null = null;
let initialScrollTop = 0;
let isTrackingGesture = false; // Flag to track if current gesture started at top

const handleTouchStart = (e: TouchEvent) => {
    // Only start tracking if we're at or very near the top of the scroll container
    if (scrollElement && scrollElement.scrollTop <= scrollTopTolerance) {
        // Gesture started at the top - enable tracking
        isTrackingGesture = true;
        touchStartY = e.touches[0].clientY;
        startY.value = touchStartY;
        initialScrollTop = scrollElement.scrollTop;
        isPulling.value = false;
        pullDistance.value = 0;
    } else {
        // Gesture did NOT start at the top - disable tracking for this entire gesture
        isTrackingGesture = false;
    }
};

const handleTouchMove = (e: TouchEvent) => {
    // CRITICAL: If this gesture didn't start at the top, ignore all touch moves
    // This prevents pull-to-refresh from activating when user scrolls up from middle of page
    if (!isTrackingGesture) {
        return;
    }

    // Ensure we're still at the top - if user scrolled down, cancel the pull
    if (!scrollElement || scrollElement.scrollTop > scrollTopTolerance) {
        // Reset if user scrolled away from top
        if (isPulling.value) {
            isPulling.value = false;
            pullDistance.value = 0;
        }
        return;
    }

    const currentY = e.touches[0].clientY;
    const distance = currentY - touchStartY;

    // Only track pull down (positive distance) and only if we started at the top
    if (distance > 0 && initialScrollTop <= scrollTopTolerance) {
        // Only show visual feedback after minimum pull distance is reached
        if (distance >= minPullDistance) {
            isPulling.value = true;
            // Apply resistance: the further you pull, the harder it gets
            // Subtract minPullDistance so the visual feedback starts from 0
            const effectiveDistance = distance - minPullDistance;
            pullDistance.value = Math.min(effectiveDistance * 0.5, threshold * 1.5);

            // Prevent default scrolling when pulling beyond minimum distance
            e.preventDefault();
        } else {
            // Below minimum distance - allow normal scrolling behavior
            isPulling.value = false;
            pullDistance.value = 0;
        }
    } else if (distance < 0) {
        // User is scrolling up - reset pull state
        isPulling.value = false;
        pullDistance.value = 0;
    }
};

const handleTouchEnd = () => {
    // Only process touch end if we were tracking this gesture
    if (isTrackingGesture) {
        if (isPulling.value && pullDistance.value >= threshold && !isRefreshing.value) {
            isRefreshing.value = true;
            emit('refresh');

            // Reset after a delay (parent should handle actual refresh)
            setTimeout(() => {
                isRefreshing.value = false;
                isPulling.value = false;
                pullDistance.value = 0;
            }, 1500);
        } else {
            // Animate back to original position
            isPulling.value = false;
            pullDistance.value = 0;
        }
    }

    // Reset tracking state for next gesture
    isTrackingGesture = false;
    initialScrollTop = 0;
};

onMounted(() => {
    // Find the scroll container (usually the main content area)
    scrollElement = document.querySelector('.overflow-y-auto') || document.documentElement;
    
    // Add touch event listeners
    document.addEventListener('touchstart', handleTouchStart, { passive: true });
    document.addEventListener('touchmove', handleTouchMove, { passive: false });
    document.addEventListener('touchend', handleTouchEnd, { passive: true });
});

onUnmounted(() => {
    document.removeEventListener('touchstart', handleTouchStart);
    document.removeEventListener('touchmove', handleTouchMove);
    document.removeEventListener('touchend', handleTouchEnd);
});

// Expose method to manually trigger refresh completion
defineExpose({
    completeRefresh: () => {
        isRefreshing.value = false;
        isPulling.value = false;
        pullDistance.value = 0;
    }
});
</script>

<template>
    <!-- Pull-to-refresh indicator (only visible on mobile) -->
    <div 
        v-if="isPulling || isRefreshing"
        class="md:hidden fixed top-0 left-0 right-0 z-50 flex items-center justify-center transition-all duration-300 ease-out"
        :style="{ 
            transform: `translateY(${Math.min(pullDistance, threshold)}px)`,
            opacity: Math.min(pullDistance / threshold, 1)
        }"
    >
        <div class="bg-surface rounded-full shadow-lg p-3 mt-4">
            <svg 
                v-if="!isRefreshing"
                class="w-6 h-6 text-indigo-600 transition-transform duration-300"
                :class="{ 'rotate-180': pullDistance >= threshold }"
                fill="none" 
                stroke="currentColor" 
                viewBox="0 0 24 24"
            >
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 14l-7 7m0 0l-7-7m7 7V3" />
            </svg>
            <svg 
                v-else
                class="w-6 h-6 text-indigo-600 animate-spin"
                fill="none" 
                stroke="currentColor" 
                viewBox="0 0 24 24"
            >
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
            </svg>
        </div>
    </div>

    <!-- Slot for page content -->
    <div 
        class="transition-transform duration-300 ease-out"
        :style="{ 
            transform: isPulling && !isRefreshing ? `translateY(${Math.min(pullDistance * 0.3, threshold * 0.3)}px)` : 'translateY(0)'
        }"
    >
        <slot />
    </div>
</template>

