import base64
import io
from pathlib import Path

from PIL import Image


def solve(data):
    items = data.get('images') or []
    if not items:
        return {'error': 'empty_batch'}
    size = data.get('size') or []
    if len(size) != 2 or not all(isinstance(value, int) and value > 0 for value in size):
        return {'error': 'empty_batch'}
    target_format = str(data.get('format') or 'PNG').upper()
    folder = Path('outputs/images')
    folder.mkdir(parents=True, exist_ok=True)
    width, height = size
    for index, item in enumerate(items, 1):
        with Image.open(io.BytesIO(base64.b64decode(item))) as source:
            thumb = source.convert('RGB').resize((width, height), Image.LANCZOS)
        thumb.save(folder / ('batch-' + str(index) + '.png'))
        if target_format != 'PNG':
            thumb.save(folder / ('batch-' + str(index) + '.' + ('jpg' if target_format == 'JPEG' else target_format.lower())),
                       format=target_format)
    return {'count': len(items), 'width': width, 'height': height, 'format': target_format}

if __name__ == '__main__':
    import json
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
