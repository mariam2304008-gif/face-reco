document.addEventListener('DOMContentLoaded', () => {
    const todayLabel = document.getElementById('todayLabel');
    const cameraDevice = document.getElementById('cameraDevice');
    const camResolution = document.getElementById('camResolution');
    const camFps = document.getElementById('camFps');
    const bandwidthLabel = document.getElementById('bandwidthLabel');
    const confidenceRange = document.getElementById('confidenceRange');
    const thresholdValue = document.getElementById('thresholdValue');
    const hudConfidence = document.getElementById('hudConfidence');
    const hudFeedTitle = document.querySelector('.hud-top span:first-child');
    const detectionLabel = document.querySelector('.detection-label');
    const detectionBox = document.querySelector('.detection-box');
    const hudNote = document.getElementById('hudNote');
    const livenessToggle = document.getElementById('livenessToggle');
    const lateCutoff = document.getElementById('lateCutoff');
    const absentCutoff = document.getElementById('absentCutoff');
    const syncHint = document.querySelector('.sync-hint');
    const modeRadios = document.querySelectorAll('input[name="operatingMode"]');

    const btnTestCamera = document.getElementById('btnTestCamera');
    const liveWebcam = document.getElementById('liveWebcam');
    const mockFeed = document.getElementById('mockFeed');
    const cameraSyncBadge = document.getElementById('cameraSyncBadge');
    const settingsForm = document.getElementById('settingsForm');
    const adminToast = document.getElementById('adminToast');
    const btnResetDefaults = document.getElementById('btnResetDefaults');
    const btnSaveSettings = document.getElementById('btnSaveSettings');

    let cameraStream = null;
    let detectInterval = null;
    let manualTriggerActive = false;
    let isAnalyzing = false;

    // 1. Live ticking date & time
    function updateClock() {
        if (!todayLabel) return;
        const now = new Date();
        const datePart = now.toLocaleDateString('en-US', {
            weekday: 'long',
            month: 'long',
            day: 'numeric'
        }).toUpperCase();
        const timePart = now.toLocaleTimeString('en-US', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit'
        });
        todayLabel.textContent = `${datePart} · ${timePart}`;
    }
    updateClock();
    setInterval(updateClock, 1000);

    // 2. Populate real connected webcams alongside preset doorway names
    async function populateRealCameras() {
        if (!navigator.mediaDevices?.enumerateDevices) return;
        try {
            const devices = await navigator.mediaDevices.enumerateDevices();
            const videoInputs = devices.filter(d => d.kind === 'videoinput');
            videoInputs.forEach((dev, idx) => {
                if (!dev.deviceId) return;
                const val = `device:${dev.deviceId}`;
                if (![...cameraDevice.options].some(o => o.value === val)) {
                    const opt = document.createElement('option');
                    opt.value = val;
                    opt.textContent = dev.label || `Connected Camera ${idx + 1}`;
                    cameraDevice.appendChild(opt);
                }
            });
        } catch (_) {}
    }

    function getSelectedMode() {
        return document.querySelector('input[name="operatingMode"]:checked')?.value || 'auto';
    }

    // 3. Update HUD & Strategy preview immediately when Operating Mode changes
    function updateOperatingModePreview() {
        const mode = getSelectedMode();
        if (syncHint) {
            syncHint.textContent = mode === 'manual'
                ? 'Active Strategy: Manual (Touch-to-Scan Kiosk)'
                : 'Active Strategy: Automatic (Continuous Doorway Scan)';
        }

        if (!cameraStream) {
            detectionLabel.textContent = mode === 'manual' ? 'Kiosk Ready (Touch Mode)' : 'Active Detection';
            hudConfidence.textContent = `${confidenceRange.value}.0%`;
            return;
        }

        if (mode === 'manual' && !manualTriggerActive) {
            detectionLabel.textContent = 'Click Box to Trigger Scan';
            hudConfidence.textContent = 'Standby';
            detectionBox.style.borderColor = '#fbbf24';
        } else {
            detectionLabel.textContent = 'Scanning for Face...';
            detectionBox.style.borderColor = '';
        }
    }

    modeRadios.forEach(r => r.addEventListener('change', updateOperatingModePreview));

    // Click the detection box in Manual Mode to run a 4-second kiosk scan
    if (detectionBox) {
        detectionBox.style.cursor = 'pointer';
        detectionBox.addEventListener('click', () => {
            if (!cameraStream || getSelectedMode() !== 'manual') return;
            manualTriggerActive = true;
            detectionLabel.textContent = 'Manual Scan Active...';
            showToast('Manual kiosk scan triggered for 4 seconds.');
            setTimeout(() => {
                manualTriggerActive = false;
                updateOperatingModePreview();
            }, 4000);
        });
    }

    // 4. Update telemetry & restart live stream if resolution/FPS/camera changes while active
    async function updateCameraTelemetry(restartIfLive = false) {
        const resFactor = { '720p': 2.4, '1080p': 4.8, '4k': 14.5 }[camResolution.value] || 4.8;
        const fpsFactor = (Number(camFps.value) || 30) / 30;
        const mbps = (resFactor * fpsFactor).toFixed(1);

        if (bandwidthLabel) {
            bandwidthLabel.textContent = `Stream bandwidth: ${mbps} Mbps (${camResolution.value} @ ${camFps.value} FPS)`;
        }
        if (hudFeedTitle) {
            const labelMap = {
                'doorway-1': 'DOORWAY 1',
                'hall-nb2': 'HALL NB2',
                'integrated': 'LOCAL WEBCAM'
            };
            const text = labelMap[cameraDevice.value] || cameraDevice.options[cameraDevice.selectedIndex]?.text.slice(0, 18).toUpperCase() || 'CAMERA';
            hudFeedTitle.textContent = `LIVE FEED | ${text} · ${camResolution.value} ${camFps.value}FPS`;
        }

        if (restartIfLive && cameraStream) {
            await stopCamera(true);
            await startCamera();
        }
    }

    cameraDevice.addEventListener('change', () => updateCameraTelemetry(true));
    camResolution.addEventListener('change', () => updateCameraTelemetry(true));
    camFps.addEventListener('change', () => updateCameraTelemetry(true));

   // 5. Real Python YuNet Deep Learning Face Detection (compatible with check_image)
    async function analyzeVideoFrame() {
        if (!cameraStream || liveWebcam.readyState < 2 || isAnalyzing) return;

        if (getSelectedMode() === 'manual' && !manualTriggerActive) {
            detectionLabel.textContent = 'Click Box to Trigger Scan';
            hudConfidence.textContent = 'Standby';
            return;
        }

        isAnalyzing = true;
        try {
            const canvas = document.createElement('canvas');
            canvas.width = 480;
            canvas.height = 360;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(liveWebcam, 0, 0, 480, 360);
            const dataUrl = canvas.toDataURL('image/jpeg', 0.8);

            const sentAt = performance.now();
            const res = await fetch('../api/vision.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'check', image: dataUrl })
            });
            const data = await res.json();

            if (cameraStream) hudNote.textContent = data.success ? `Face engine · ${Math.round(performance.now() - sentAt)} ms` : 'Face engine unavailable';

            if (!data.success) {
                detectionLabel.textContent = 'Vision Engine Error';
                hudConfidence.textContent = 'ERR';
                return;
            }

            if (!data.faces_count || data.faces_count === 0) {
                detectionLabel.textContent = 'No Face Detected';
                hudConfidence.textContent = '0.0%';
                detectionBox.style.borderColor = '#ef4444';
                return;
            }

            if (data.faces_count > 1) {
                detectionLabel.textContent = `Multiple Faces (${data.faces_count})`;
                hudConfidence.textContent = `${Number(data.confidence || 0).toFixed(1)}%`;
                detectionBox.style.borderColor = '#f59e0b';
                return;
            }

            const score = Number(data.confidence) || 0;
            const threshold = Number(confidenceRange.value) || 85;
            const poseNote = data.pose_label && data.pose_label !== '—' ? ` · ${data.pose_label}` : '';
            hudConfidence.textContent = `${score.toFixed(1)}%`;

            if (score >= threshold && data.ok) {
                detectionLabel.textContent = `Face Verified${poseNote}`;
                detectionBox.style.borderColor = '#22c55e';
            } else {
                detectionLabel.textContent = `${data.pose_label || 'Adjust Position'} (${threshold}% req)`;
                detectionBox.style.borderColor = '#f59e0b';
            }
        } catch (err) {
            console.warn('Vision API error:', err);
        } finally {
            isAnalyzing = false;
        }
    }

    async function startCamera() {
        const resMap = {
            '720p': { width: 1280, height: 720 },
            '1080p': { width: 1920, height: 1080 },
            '4k': { width: 3840, height: 2160 }
        };
        const dims = resMap[camResolution.value] || { width: 1280, height: 720 };
        const videoConstraints = {
            width: { ideal: dims.width },
            height: { ideal: dims.height },
            frameRate: { ideal: Number(camFps.value) || 30 }
        };
        if (cameraDevice.value.startsWith('device:')) {
            videoConstraints.deviceId = { exact: cameraDevice.value.replace('device:', '') };
        }

        try {
            cameraStream = await navigator.mediaDevices.getUserMedia({ video: videoConstraints });
            await populateRealCameras();
            liveWebcam.srcObject = cameraStream;
            liveWebcam.style.display = 'block';
            hudNote.textContent = 'Camera on';
            mockFeed.style.background = 'transparent';
            btnTestCamera.innerHTML = `<span>Stop Camera</span>`;
            cameraSyncBadge.innerHTML = `<span class="tiny-dot green"></span> Webcam Live (${camResolution.value})`;
            updateOperatingModePreview();

            detectInterval = setInterval(analyzeVideoFrame, 750);
            showToast(`Camera started (${camResolution.value} @ ${camFps.value} FPS).`);
        } catch (err) {
            showToast('Could not access webcam. Check browser camera permissions.');
        }
    }

    async function stopCamera(silent = false) {
        if (detectInterval) {
            clearInterval(detectInterval);
            detectInterval = null;
        }
        if (cameraStream) {
            cameraStream.getTracks().forEach(track => track.stop());
            cameraStream = null;
        }
        manualTriggerActive = false;
        isAnalyzing = false;
        liveWebcam.srcObject = null;
        liveWebcam.style.display = 'none';
        hudNote.textContent = 'Camera off';
        mockFeed.style.background = '';
        btnTestCamera.innerHTML = `<span>Test Camera</span>`;
        cameraSyncBadge.innerHTML = `<span class="tiny-dot green"></span> Signal synchronized`;
        detectionBox.style.borderColor = '';
        detectionLabel.textContent = 'Active Detection';
        hudConfidence.textContent = `${confidenceRange.value}.0%`;
        if (!silent) showToast('Camera feed stopped.');
    }

    btnTestCamera.addEventListener('click', async () => {
        if (!cameraStream) {
            await startCamera();
        } else {
            await stopCamera(false);
        }
    });

    function applySettingsToUI(s, strategyName) {
        if (s.camera_source && [...cameraDevice.options].some(o => o.value === s.camera_source)) {
            cameraDevice.value = s.camera_source;
        }
        if (s.resolution && [...camResolution.options].some(o => o.value === s.resolution)) {
            camResolution.value = s.resolution;
        }
        if (s.fps && [...camFps.options].some(o => o.value === String(s.fps))) {
            camFps.value = String(s.fps);
        }

        const conf = Number(s.confidence_threshold) || 85;
        confidenceRange.value = conf;
        thresholdValue.textContent = `${conf}%`;
        hudConfidence.textContent = `${conf}.0%`;

        livenessToggle.checked = Number(s.liveness_enabled) === 1;
        lateCutoff.value = Number(s.late_cutoff) || 10;
        absentCutoff.value = Number(s.absent_cutoff) || 20;

        const modeRadio = document.querySelector(`input[name="operatingMode"][value="${s.operating_mode || 'auto'}"]`);
        if (modeRadio) modeRadio.checked = true;

        if (syncHint && strategyName) {
            syncHint.textContent = `Active Strategy: ${strategyName}`;
        }

        updateCameraTelemetry(false);
        updateOperatingModePreview();
    }

    async function loadSettingsFromServer() {
        try {
            const res = await fetch('../api/settings.php');
            const data = await res.json();
            if (data.success && data.settings) {
                applySettingsToUI(data.settings, data.strategy_name);
            }
        } catch (err) {
            console.warn('Could not fetch settings from server:', err);
        }
    }

    async function saveSettingsToServer(payload, successMsg) {
        btnSaveSettings.disabled = true;
        try {
            const res = await fetch('../api/settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();

            if (!data.success) {
                showToast(data.message || 'Validation error while saving settings.');
                return;
            }

            if (data.settings) {
                applySettingsToUI(data.settings, data.strategy_name);
            }
            showToast(successMsg);
        } catch (err) {
            showToast('Server connection error. Make sure XAMPP Apache is running.');
        } finally {
            btnSaveSettings.disabled = false;
        }
    }

    confidenceRange.addEventListener('input', (e) => {
        const val = e.target.value;
        thresholdValue.textContent = `${val}%`;
        if (!cameraStream) hudConfidence.textContent = `${val}.0%`;
    });

    settingsForm.addEventListener('submit', async (e) => {
        e.preventDefault();

        const payload = {
            camera_source: cameraDevice.value,
            resolution: camResolution.value,
            fps: Number(camFps.value),
            confidence_threshold: Number(confidenceRange.value),
            liveness_enabled: livenessToggle.checked ? 1 : 0,
            late_cutoff: Number(lateCutoff.value),
            absent_cutoff: Number(absentCutoff.value),
            operating_mode: getSelectedMode()
        };

        await saveSettingsToServer(payload, 'System & recognition parameters saved to database!');
    });

    btnResetDefaults.addEventListener('click', async () => {
        const defaults = {
            camera_source: 'doorway-1',
            resolution: '1080p',
            fps: 30,
            confidence_threshold: 85,
            liveness_enabled: 1,
            late_cutoff: 10,
            absent_cutoff: 20,
            operating_mode: 'auto'
        };

        await saveSettingsToServer(defaults, 'Settings reset to factory defaults and synced.');
    });

    function showToast(msg) {
        if (!adminToast) return;
        adminToast.textContent = msg;
        adminToast.classList.add('show');
        setTimeout(() => adminToast.classList.remove('show'), 3200);
    }

    populateRealCameras();
    loadSettingsFromServer();
});