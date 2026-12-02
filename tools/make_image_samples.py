"""Build the sample pictures the six image-processing projects ship.

The files are small, deterministic and drawn with Pillow, so the repository
carries real pictures instead of a script that has to run before a project
works. Run from the repository root:

    python3 tools/make_image_samples.py
"""

from pathlib import Path

from PIL import Image, ImageDraw

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'curriculum' / 'data' / 'images'


def gradient(width, height, start, end):
    image = Image.new('RGB', (width, height))
    pixels = image.load()
    for y in range(height):
        for x in range(width):
            t = (x / max(1, width - 1) + y / max(1, height - 1)) / 2
            pixels[x, y] = tuple(round(start[i] + (end[i] - start[i]) * t) for i in range(3))
    return image


def resize_sample():
    image = gradient(240, 180, (32, 96, 160), (232, 168, 88))
    draw = ImageDraw.Draw(image)
    draw.ellipse((60, 40, 180, 140), fill=(250, 250, 250), outline=(20, 30, 50), width=3)
    draw.rectangle((100, 80, 140, 120), fill=(20, 30, 50))
    return image


def crop_sample():
    image = Image.new('RGB', (240, 180), (18, 26, 38))
    draw = ImageDraw.Draw(image)
    draw.rectangle((30, 25, 210, 155), fill=(244, 196, 120), outline=(255, 255, 255), width=2)
    draw.polygon([(60, 140), (120, 60), (180, 140)], fill=(56, 128, 96))
    draw.ellipse((150, 45, 185, 80), fill=(250, 214, 120))
    return image


def grayscale_sample():
    image = Image.new('RGB', (240, 180), (245, 245, 245))
    draw = ImageDraw.Draw(image)
    colours = [(220, 60, 60), (60, 160, 90), (60, 90, 200), (230, 190, 60),
               (140, 70, 180), (40, 180, 180)]
    for index, colour in enumerate(colours):
        x = 15 + (index % 3) * 75
        y = 15 + (index // 3) * 85
        draw.rectangle((x, y, x + 60, y + 70), fill=colour)
    return image


def enhance_sample():
    # Deliberately dim: the lesson is that brightness and contrast bring back a
    # picture that is too dark to read.
    image = gradient(240, 180, (10, 14, 22), (46, 40, 34))
    draw = ImageDraw.Draw(image)
    draw.rectangle((70, 60, 170, 140), fill=(70, 62, 50))
    draw.text((86, 92), 'NOVENTIX', fill=(96, 88, 72))
    return image


def filters_sample():
    image = Image.new('RGB', (240, 180), (250, 250, 250))
    draw = ImageDraw.Draw(image)
    for step in range(0, 240, 16):
        draw.line((step, 0, step, 180), fill=(40, 40, 40), width=1)
    for step in range(0, 180, 16):
        draw.line((0, step, 240, step), fill=(40, 40, 40), width=1)
    draw.rectangle((80, 50, 160, 130), fill=(30, 110, 200))
    return image


def batch_samples():
    first = gradient(160, 120, (200, 60, 40), (240, 200, 60))
    second = gradient(160, 120, (40, 140, 200), (60, 220, 160))
    third = gradient(160, 120, (120, 60, 180), (240, 120, 180))
    return [first, second, third]


def main():
    OUT.mkdir(parents=True, exist_ok=True)
    for name, image in [('resize-sample.png', resize_sample()),
                        ('crop-sample.png', crop_sample()),
                        ('grayscale-sample.png', grayscale_sample()),
                        ('enhance-sample.png', enhance_sample()),
                        ('filters-sample.png', filters_sample())]:
        image.save(OUT / name, format='PNG', optimize=True)
    for index, image in enumerate(batch_samples(), 1):
        image.save(OUT / f'batch-{index}.png', format='PNG', optimize=True)
    print('wrote', len(list(OUT.glob('*.png'))), 'pictures to', OUT.relative_to(ROOT))


if __name__ == '__main__':
    main()
