#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEST="$ROOT/plugins/offline_medicine_ocr/android/src/main/assets/models"
mkdir -p "$DEST/det" "$DEST/rec"

curl --fail --location --retry 3 -o "$DEST/det/inference.onnx"   "https://huggingface.co/PaddlePaddle/PP-OCRv5_mobile_det_onnx/resolve/main/inference.onnx"
curl --fail --location --retry 3 -o "$DEST/rec/inference.onnx"   "https://huggingface.co/PaddlePaddle/PP-OCRv5_mobile_rec_onnx/resolve/main/inference.onnx"
curl --fail --location --retry 3 -o "$DEST/rec/inference.yml"   "https://huggingface.co/PaddlePaddle/PP-OCRv5_mobile_rec_onnx/resolve/main/inference.yml"

echo "PP-OCRv5 mobile assets downloaded to $DEST"
