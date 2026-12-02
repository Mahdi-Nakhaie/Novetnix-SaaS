import base64
import io
from pathlib import Path

from PIL import Image


def solve(data):
    source = data.get('image')
    image = Image.open(io.BytesIO(base64.b64decode(source))) if source else Image.open(data['image_path'])
    box = data.get('box') or []
    if len(box) != 4 or not all(isinstance(value, int) for value in box):
        return {'error': 'invalid_box'}
    left, top, right, bottom = box
    if left < 0 or top < 0 or right > image.width or bottom > image.height or left >= right or top >= bottom:
        return {'error': 'invalid_box'}
    cropped = image.crop((left, top, right, bottom))
    rotated = cropped.rotate(int(data.get('angle', 0)), expand=True)
    target = Path('outputs/images/cropped.png')
    target.parent.mkdir(parents=True, exist_ok=True)
    rotated.save(target)
    return {'width': rotated.width, 'height': rotated.height, 'mode': rotated.mode}

if __name__ == '__main__':
    import json
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
