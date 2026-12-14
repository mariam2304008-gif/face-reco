<?php
declare(strict_types=1);

require_once __DIR__ . '/../models/Settings.php';
require_once __DIR__ . '/ScanStrategy.php';

class SettingsController {
    private Settings $settingsModel;

    public function __construct() {
        $this->settingsModel = new Settings();
    }

    public function fetch(): array {
        $settings = $this->settingsModel->getSettings();
        $context  = new ScanContext($settings['operating_mode'] ?? 'auto');

        return [
            'success'       => true,
            'settings'      => $settings,
            'strategy_name' => $context->getStrategy()->getModeName()
        ];
    }

    public function save(array $data): array {
        $cameraSource = trim($data['camera_source'] ?? 'doorway-1');
        $resolution   = trim($data['resolution'] ?? '1080p');
        $fps          = (int)($data['fps'] ?? 30);
        $confidence   = (int)($data['confidence_threshold'] ?? 85);
        $liveness     = !empty($data['liveness_enabled']) ? 1 : 0;
        $lateCutoff   = (int)($data['late_cutoff'] ?? 10);
        $absentCutoff = (int)($data['absent_cutoff'] ?? 20);
        $mode         = strtolower(trim($data['operating_mode'] ?? 'auto'));

        if ($cameraSource === '') {
            return ['success' => false, 'message' => 'Camera source cannot be empty.'];
        }
        if (!in_array($resolution, ['720p', '1080p', '4k', '640x480', '1280x720', '1920x1080'], true)) {
            return ['success' => false, 'message' => 'Invalid camera resolution selected.'];
        }
        if ($fps < 5 || $fps > 60) {
            return ['success' => false, 'message' => 'FPS must be between 5 and 60.'];
        }
        if ($confidence < 50 || $confidence > 99) {
            return ['success' => false, 'message' => 'Confidence threshold must be between 50% and 99%.'];
        }
        if ($lateCutoff < 1 || $absentCutoff <= $lateCutoff) {
            return ['success' => false, 'message' => 'Absent cutoff must be greater than late cutoff.'];
        }
        if (!in_array($mode, ['auto', 'manual'], true)) {
            return ['success' => false, 'message' => 'Operating mode must be either auto or manual.'];
        }

        $saved = $this->settingsModel->updateSettings([
            'camera_source'        => $cameraSource,
            'resolution'           => $resolution,
            'fps'                  => $fps,
            'confidence_threshold' => $confidence,
            'liveness_enabled'     => $liveness,
            'late_cutoff'          => $lateCutoff,
            'absent_cutoff'        => $absentCutoff,
            'operating_mode'       => $mode,
        ]);

        if (!$saved) {
            return ['success' => false, 'message' => 'Failed to save system settings.'];
        }

        return $this->fetch();
    }
}