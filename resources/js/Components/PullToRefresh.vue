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

let touchStartY = 0;
let scrollElement: HTMLElement | null = null;

const handleTouchStart = (e: TouchEvent) => {
    // Only start tracking if we're at the top of the scroll container
    if (scrollElement && scrollElement.scrollTop === 0) {
        touchStartY = e.touches[0].clientY;
        startY.value = touchStartY;
        isPulling.value = false;
    }
};

const handleTouchMove = (e: TouchEvent) => {
    if (!scrollElement || scrollElement.scrollTop > 0) {
        return;
    }

    const currentY = e.touches[0].clientY;
    const distance = currentY - touchStartY;

    // Only track pull down (positive distance)
    if (distance > 0) {
        isPulling.value = true;
        // Apply resistance: the further you pull, the harder it gets
        pullDistance.value = Math.min(distance * 0.5, threshold * 1.5);
        
        // Prevent default scrolling when pulling
        if (distance > 10) {
            e.preventDefault();
        }
    }
};

const handleTouchEnd = () => {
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
        <div class="bg-white rounded-full shadow-lg p-3 mt-4">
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

