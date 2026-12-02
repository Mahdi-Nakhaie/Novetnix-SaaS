import base64
import io
from pathlib import Path

from PIL import Image, ImageEnhance


def solve(data):
    source = data.get('image')
    image = Image.open(io.BytesIO(base64.b64decode(source))) if source else Image.open(data['image_path'])
    factor = data.get('brightness')
    if not isinstance(factor, (int, float)) or factor <= 0:
        return {'error': 'invalid_factor'}
    # Brightness is the step result.json reports; contrast and sharpness are
    # applied only when the case asks for them, so the reported pixel is the
    # brightness the criteria check.
    enhanced = ImageEnhance.Brightness(image).enhance(float(factor))
    if isinstance(data.get('contrast'), (int, float)):
        enhanced = ImageEnhance.Contrast(enhanced).enhance(float(data['contrast']))
    if isinstance(data.get('sharpness'), (int, float)):
        enhanced = ImageEnhance.Sharpness(enhanced).enhance(float(data['sharpness']))
    target = Path('outputs/images/enhanced.png')
    target.parent.mkdir(parents=True, exist_ok=True)
    enhanced.save(target)
    pixel = enhanced.convert('RGB').getpixel((enhanced.width // 2, enhanced.height // 2))
    return {'width': enhanced.width, 'height': enhanced.height, 'mode': enhanced.mode,
            'pixel': list(pixel)}

if __name__ == '__main__':
    import json
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
