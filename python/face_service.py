import sys
import os
import json
import math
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

# ---- tuning knobs ----
MAX_SIDE = 960          # resize big photos down to this
DETECT_SCORE = 0.7      # min YuNet confidence
MIN_FACE_FRAC = 0.20    # face width must be >= 20% of image width
MAX_YAW = 0.25          # head turn left/right (0 = frontal)
MAX_ROLL = 15           # head tilt in degrees
MAX_OFF_X = 0.20        # face centre may be this far from image centre
MAX_OFF_Y = 0.25
MIN_SHARPNESS = 15.0    # Laplacian variance; raise if blurry photos slip through


def ensure_models():
    if not os.path.exists(YUNET_PATH):
        urllib.request.urlretrieve(YUNET_URL, YUNET_PATH)
    if not os.path.exists(SFACE_PATH):
        urllib.request.urlretrieve(SFACE_URL, SFACE_PATH)


def load_image(path):
    img = cv2.imread(path)  # honours EXIF rotation (phone photos)
    if img is None:
        return None
    h, w = img.shape[:2]
    m = max(h, w)
    if m > MAX_SIDE:
        s = MAX_SIDE / m
        img = cv2.resize(img, (int(w * s), int(h * s)), interpolation=cv2.INTER_AREA)
    return img


def get_faces(img):
    h, w = img.shape[:2]
    detector = cv2.FaceDetectorYN.create(
        model=YUNET_PATH, config="", input_size=(w, h),
        score_threshold=DETECT_SCORE, nms_threshold=0.3, top_k=5
    )
    _, faces = detector.detect(img)
    return [] if faces is None else list(faces)


def assess(img, face):
    """Measure size, sharpness, head turn/tilt and centering for one face."""
    h, w = img.shape[:2]
    x, y, fw, fh = [float(v) for v in face[:4]]
    r_eye = np.array(face[4:6], dtype=np.float32)
    l_eye = np.array(face[6:8], dtype=np.float32)
    nose = np.array(face[8:10], dtype=np.float32)

    eye_dist = max(float(np.linalg.norm(l_eye - r_eye)), 1e-6)
    yaw = float((nose[0] - (r_eye[0] + l_eye[0]) / 2.0) / eye_dist)
    roll = math.degrees(math.atan2(float(l_eye[1] - r_eye[1]), float(l_eye[0] - r_eye[0])))

    off_x = abs((x + fw / 2) / w - 0.5)
    off_y = abs((y + fh / 2) / h - 0.5)
    size_frac = fw / w

    x0, y0 = max(0, int(x)), max(0, int(y))
    crop = img[y0:int(y + fh), x0:int(x + fw)]
    if crop.size == 0:
        sharp = 0.0
    else:
        gray = cv2.cvtColor(cv2.resize(crop, (96, 96)), cv2.COLOR_BGR2GRAY)
        sharp = float(cv2.Laplacian(gray, cv2.CV_64F).var())

    return {
        "size_ok": size_frac >= MIN_FACE_FRAC,
        "sharp_ok": sharp >= MIN_SHARPNESS,
        "yaw_ok": abs(yaw) <= MAX_YAW,
        "roll_ok": abs(roll) <= MAX_ROLL,
        "centered": off_x <= MAX_OFF_X and off_y <= MAX_OFF_Y,
        "yaw": round(yaw, 3), "roll": round(roll, 1), "sharpness": round(sharp, 1),
        "size_frac": round(size_frac, 3),
    }


def check_image(path):
    """Fast live check used by the Register Face page."""
    img = load_image(path)
    if img is None:
        return {"success": False, "error": "Could not read image."}

    faces = get_faces(img)
    if len(faces) == 0:
        return {"success": True, "faces_count": 0, "face_state": "none",
                "pose_label": "—", "ok": False}
    if len(faces) > 1:
        return {"success": True, "faces_count": len(faces), "face_state": "multiple",
                "pose_label": "—", "ok": False}

    a = assess(img, faces[0])
    if not a["size_ok"]:
        state, label = "small", "Move closer"
    elif not a["sharp_ok"]:
        state, label = "blurry", "Hold still"
    else:
        state = "ok"
        if not a["yaw_ok"]:
            label = "Face the camera"
        elif not a["roll_ok"]:
            label = "Straighten your head"
        elif not a["centered"]:
            label = "Move to center"
        else:
            label = "Centered"

    return {
        "success": True, "faces_count": 1, "face_state": state, "pose_label": label,
        "confidence": round(float(faces[0][14]) * 100, 1),
        "ok": state == "ok" and label == "Centered",
        "debug": a,
    }


def extract_embedding(path):
    """Enrollment: strict quality gate, then a 128-D SFace embedding."""
    img = load_image(path)
    if img is None:
        return {"success": False, "error": "Could not read image."}

    faces = get_faces(img)
    if len(faces) == 0:
        return {"success": False, "error": "No clear face detected."}
    if len(faces) > 1:
        return {"success": False, "faces_count": len(faces), "error": "More than one face detected."}

    face = faces[0]
    a = assess(img, face)
    if not a["size_ok"]:
        return {"success": False, "error": "Face is too small. Move closer."}
    if not a["sharp_ok"]:
        return {"success": False, "error": "Photo is blurry."}
    if not a["yaw_ok"]:
        return {"success": False, "error": "Face is turned. Look straight at the camera."}
    if not a["roll_ok"]:
        return {"success": False, "error": "Head is tilted. Keep it straight."}

    recognizer = cv2.FaceRecognizerSF.create(model=SFACE_PATH, config="")
    aligned = recognizer.alignCrop(img, face)
    embedding = recognizer.feature(aligned).flatten().tolist()

    return {
        "success": True,
        "faces_count": 1,
        "confidence": round(float(face[14]) * 100, 1),
        "embedding": embedding,
    }


def match_embeddings(emb1, emb2, cosine_threshold=0.363):
    recognizer = cv2.FaceRecognizerSF.create(model=SFACE_PATH, config="")
    v1 = np.array([emb1], dtype=np.float32)
    v2 = np.array([emb2], dtype=np.float32)
    score = float(recognizer.match(v1, v2, cv2.FaceRecognizerSF_FR_COSINE))
    similarity_pct = round(max(0.0, min(99.9, (score / 0.65) * 100.0)), 1)
    return {"success": True, "matched": score >= cosine_threshold,
            "cosine_score": round(score, 4), "similarity_pct": similarity_pct}


if __name__ == "__main__":
    try:
        ensure_models()
        mode = sys.argv[1] if len(sys.argv) > 1 else "check"

        if mode == "check":
            print(json.dumps(check_image(sys.argv[2])))

        elif mode == "embed":
            print(json.dumps(extract_embedding(sys.argv[2])))

        elif mode == "compare":   # terminal test: python face_service.py compare a.jpg b.jpg
            a, b = extract_embedding(sys.argv[2]), extract_embedding(sys.argv[3])
            if not a.get("success") or not b.get("success"):
                print(json.dumps({"success": False, "a": a.get("error"), "b": b.get("error")}))
            else:
                print(json.dumps(match_embeddings(a["embedding"], b["embedding"])))

        elif mode == "verify":
            with open(sys.argv[2], "r", encoding="utf-8") as f:
                p = json.load(f)
            print(json.dumps(match_embeddings(p["emb1"], p["emb2"])))

        else:
            print(json.dumps({"success": False, "error": "Unknown mode: " + mode}))

    except Exception as exc:
        print(json.dumps({"success": False, "error": str(exc)}))