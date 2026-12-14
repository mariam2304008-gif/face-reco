<?php
declare(strict_types=1);

interface ScanStrategy {
    public function getModeName(): string;
    public function evaluateScan(float $confidence, int $minThreshold, bool $livenessPassed, bool $livenessRequired): array;
}

class AutoScanStrategy implements ScanStrategy {
    public function getModeName(): string {
        return 'Automatic (Continuous Doorway Scan)';
    }

    public function evaluateScan(float $confidence, int $minThreshold, bool $livenessPassed, bool $livenessRequired): array {
        // Automatic mode enforces strict liveness and adds a +2% buffer to prevent false doorway triggers
        $effectiveThreshold = min(99, $minThreshold + 2);

        if ($livenessRequired && !$livenessPassed) {
            return ['accepted' => false, 'reason' => 'Auto-scan rejected: liveness check failed.'];
        }
        if ($confidence < $effectiveThreshold) {
            return ['accepted' => false, 'reason' => "Auto-scan rejected: confidence {$confidence}% below {$effectiveThreshold}%."];
        }
        return ['accepted' => true, 'reason' => 'Verified automatically at doorway.'];
    }
}

class ManualScanStrategy implements ScanStrategy {
    public function getModeName(): string {
        return 'Manual (Touch-to-Scan Kiosk)';
    }

    public function evaluateScan(float $confidence, int $minThreshold, bool $livenessPassed, bool $livenessRequired): array {
        // Manual kiosk mode uses the exact configured threshold since an operator/student initiates the scan
        if ($livenessRequired && !$livenessPassed) {
            return ['accepted' => false, 'reason' => 'Manual scan rejected: liveness check failed.'];
        }
        if ($confidence < $minThreshold) {
            return ['accepted' => false, 'reason' => "Manual scan rejected: confidence {$confidence}% below {$minThreshold}%."];
        }
        return ['accepted' => true, 'reason' => 'Verified via manual kiosk scan.'];
    }
}

class ScanContext {
    private ScanStrategy $strategy;

    public function __construct(string $operatingMode) {
        $this->strategy = ($operatingMode === 'manual')
            ? new ManualScanStrategy()
            : new AutoScanStrategy();
    }

    public function getStrategy(): ScanStrategy {
        return $this->strategy;
    }
}