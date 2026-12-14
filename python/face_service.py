import sys
import os
import json
import urllib.request
import cv2
import numpy as np

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
MODELS_DIR = os.path.join(BASE_DIR, "models")
os.makedirs(MODELS_DIR, exist_ok=True)

YUNET_PATH = os.path.join(MODELS_DIR, "face_detection_yunet_2023mar.onnx")
SFACE_PATH = os.path.join(MODELS_DIR, "face_recognition_sface_2021dec.onnx")

YUNET_URL = "https://github.com/opencv/opencv_zoo/raw/main/models/face_detection_yunet/face_detection_yunet_2023mar.onnx"
SFACE_URL = "https://github.com/opencv/opencv_zoo/raw/main/models/face_recognition_sface/face_recognition_sface_2021dec.onnx"


def ensure_models():
    """Download official OpenCV Zoo ONNX deep learning models once if missing."""
    if not os.path.exists(YUNET_PATH):
        urllib.request.urlretrieve(YUNET_URL, YUNET_PATH)
    if not os.path.exists(SFACE_PATH):
        urllib.request.urlretrieve(SFACE_URL, SFACE_PATH)


def detect_face(image_path: str, min_score: float = 0.65) -> dict:
    """
    Runs deep learning YuNet face detection on an image.
    Returns face_detected=False for hands, walls, or covered lenses.
    """
    img = cv2.imread(image_path)
    if img is None:
        return {"success": False, "error": "Could not read image frame."}

    h, w = img.shape[:2]
    detector = cv2.FaceDetectorYN.create(
        model=YUNET_PATH,
        config="",
        input_size=(w, h),
        score_threshold=min_score,
        nms_threshold=0.3,
        top_k=5
    )

    _, faces = detector.detect(img)
    if faces is None or len(faces) == 0:
        return {
            "success": True,
            "face_detected": False,
            "faces_count": 0,
            "confidence": 0.0
        }

    # Pick highest-confidence face
    best_face = max(faces, key=lambda f: float(f[14]))
    raw_score = float(best_face[14])  # YuNet confidence in [0.0, 1.0]
    confidence_pct = round(raw_score * 100.0, 1)

    return {
        "success": True,
        "face_detected": True,
        "faces_count": int(len(faces)),
        "confidence": confidence_pct,
        "box": [int(best_face[0]), int(best_face[1]), int(best_face[2]), int(best_face[3])],
        "_face_row": best_face,
        "_img": img
    }


def extract_embedding(image_path: str) -> dict:
    """
    Extracts a 128-D SFace deep learning embedding vector for student enrollment.
    (Shared helper for Face Registration & Attendance Scanning pages)
    """
    det = detect_face(image_path)
    if not det.get("success"):
        return det
    if not det.get("face_detected"):
        return {"success": False, "error": "No clear face detected in frame."}

    recognizer = cv2.FaceRecognizerSF.create(model=SFACE_PATH, config="")
    aligned = recognizer.alignCrop(det["_img"], det["_face_row"])
    embedding = recognizer.feature(aligned).flatten().tolist()

    return {
        "success": True,
        "confidence": det["confidence"],
        "embedding": embedding
    }


def match_embeddings(emb1: list, emb2: list, cosine_threshold: float = 0.363) -> dict:
    """
    Compares two 128-D SFace embeddings using Cosine Similarity.
    OpenCV SFace recommended cosine threshold is 0.363.
    """
    recognizer = cv2.FaceRecognizerSF.create(model=SFACE_PATH, config="")
    v1 = np.array([emb1], dtype=np.float32)
    v2 = np.array([emb2], dtype=np.float32)
    score = float(recognizer.match(v1, v2, cv2.FaceRecognizerSF_FR_COSINE))

    # Map cosine score onto an intuitive 0-100% similarity scale
    similarity_pct = round(max(0.0, min(99.9, (score / 0.65) * 100.0)), 1)
    return {
        "success": True,
        "matched": score >= cosine_threshold,
        "cosine_score": round(score, 4),
        "similarity_pct": similarity_pct
    }


if __name__ == "__main__":
    try:
        ensure_models()
        mode = sys.argv[1] if len(sys.argv) > 1 else "detect"

        if mode == "detect":
            img_path = sys.argv[2]
            res = detect_face(img_path)
            res.pop("_face_row", None)
            res.pop("_img", None)
            print(json.dumps(res))

        elif mode == "embed":
            img_path = sys.argv[2]
            print(json.dumps(extract_embedding(img_path)))

        elif mode == "verify":
            payload_path = sys.argv[2]
            with open(payload_path, "r", encoding="utf-8") as f:
                payload = json.load(f)
            print(json.dumps(match_embeddings(payload["emb1"], payload["emb2"])))

        else:
            print(json.dumps({"success": False, "error": f"Unknown mode: {mode}"}))

    except Exception as exc:
        print(json.dumps({"success": False, "error": str(exc)}))