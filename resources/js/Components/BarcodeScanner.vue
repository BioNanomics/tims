<script setup lang="ts">
import { ref, onMounted, onUnmounted } from 'vue';
import { Html5Qrcode, Html5QrcodeSupportedFormats } from 'html5-qrcode';

const emit = defineEmits<{
    (e: 'scanned', value: string): void;
    (e: 'error', message: string): void;
    (e: 'close'): void;
}>();

const scannerContainerId = 'barcode-scanner-container';
const isScanning = ref(false);
const errorMessage = ref('');
const hasCamera = ref(true);

let html5QrCode: Html5Qrcode | null = null;

const supportedFormats = [
    Html5QrcodeSupportedFormats.EAN_13,
    Html5QrcodeSupportedFormats.EAN_8,
    Html5QrcodeSupportedFormats.UPC_A,
    Html5QrcodeSupportedFormats.UPC_E,
    Html5QrcodeSupportedFormats.CODE_128,
    Html5QrcodeSupportedFormats.CODE_39,
    Html5QrcodeSupportedFormats.CODE_93,
    Html5QrcodeSupportedFormats.ITF,
    Html5QrcodeSupportedFormats.QR_CODE,
    Html5QrcodeSupportedFormats.DATA_MATRIX,
];

const startScanning = async () => {
    errorMessage.value = '';

    try {
        // Check if camera is available
        const devices = await Html5Qrcode.getCameras();
        if (!devices || devices.length === 0) {
            hasCamera.value = false;
            errorMessage.value = 'No camera found on this device';
            emit('error', errorMessage.value);
            return;
        }

        html5QrCode = new Html5Qrcode(scannerContainerId, {
            formatsToSupport: supportedFormats,
            verbose: false,
        });

        isScanning.value = true;

        // Calculate responsive qrbox size based on viewport
        // Use 80% of viewport width (max 400px) and 50% of viewport height (max 300px)
        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        const qrboxWidth = Math.min(viewportWidth * 0.8, 400);
        const qrboxHeight = Math.min(viewportHeight * 0.5, 300);

        await html5QrCode.start(
            {
                facingMode: 'environment', // Use back camera
                // Advanced camera constraints for better scanning
                advanced: [
                    {
                        focusMode: 'continuous',
                        zoom: { ideal: 1.0, min: 1.0, max: 3.0 }
                    }
                ]
            },
            {
                fps: 15, // Increased from 10 for better responsiveness
                qrbox: { width: qrboxWidth, height: qrboxHeight },
                aspectRatio: 1.5,
                // Disable beep sound
                disableFlip: false,
                // Use the entire video feed for detection, not just the qrbox
                // This allows detection even when barcode is outside the visual frame
                videoConstraints: {
                    facingMode: 'environment',
                    aspectRatio: 1.5,
                    // Request higher resolution for better barcode detection
                    width: { ideal: 1920 },
                    height: { ideal: 1080 }
                }
            },
            (decodedText) => {
                // Success callback
                stopScanning();
                emit('scanned', decodedText);
            },
            () => {
                // Error callback (called frequently when no code detected, ignore)
            }
        );
    } catch (err: any) {
        isScanning.value = false;
        if (err.name === 'NotAllowedError') {
            errorMessage.value = 'Camera permission denied. Please allow camera access to scan barcodes.';
        } else if (err.name === 'NotFoundError') {
            errorMessage.value = 'No camera found on this device.';
            hasCamera.value = false;
        } else {
            errorMessage.value = `Failed to start scanner: ${err.message || err}`;
        }
        emit('error', errorMessage.value);
    }
};

const stopScanning = async () => {
    if (html5QrCode && isScanning.value) {
        try {
            await html5QrCode.stop();
        } catch (err) {
            // Ignore stop errors
        }
    }
    isScanning.value = false;
};

const handleClose = () => {
    stopScanning();
    emit('close');
};

onMounted(() => {
    startScanning();
});

onUnmounted(() => {
    stopScanning();
});
</script>

<template>
    <div class="fixed inset-0 z-50 bg-black bg-opacity-90 flex flex-col">
        <!-- Header -->
        <div class="flex items-center justify-between p-4 bg-black bg-opacity-50">
            <h2 class="text-white text-lg font-medium">Scan Barcode</h2>
            <button
                @click="handleClose"
                type="button"
                class="text-white hover:text-gray-300 p-2"
                aria-label="Close scanner"
            >
                <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <!-- Scanner viewport -->
        <div class="flex-1 flex flex-col items-center justify-center p-4">
            <div
                :id="scannerContainerId"
                class="w-full max-w-md bg-black rounded-lg overflow-hidden"
            ></div>

            <!-- Scanning indicator -->
            <div v-if="isScanning" class="mt-4 flex items-center gap-2 text-white">
                <svg class="animate-spin h-5 w-5" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                <span>Scanning... Point camera at barcode</span>
            </div>

            <!-- Error message -->
            <div v-if="errorMessage" class="mt-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded-lg max-w-md">
                <div class="flex items-start gap-2">
                    <svg class="h-5 w-5 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd" />
                    </svg>
                    <p>{{ errorMessage }}</p>
                </div>
            </div>
        </div>

        <!-- Footer with instructions -->
        <div class="p-4 bg-black bg-opacity-50 text-center">
            <p class="text-gray-300 text-sm">
                Point camera at barcode - detection works across the entire screen
            </p>
        </div>
    </div>
</template>

