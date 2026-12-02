"""Rebuild the public 1200x630 sharing image with Pillow and the bundled fonts.
Run with a Python environment that has Pillow. No network access or customer data.
"""
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont

root = Path(__file__).resolve().parents[1]
image = Image.new('RGB', (1200, 630), '#fbf9f3')
draw = ImageDraw.Draw(image)
ink, green, muted, rule = '#232923', '#254a32', '#505c50', '#b4bcad'
sans = root / 'public/fonts/ibm-plex-sans.ttf'
serif = root / 'public/fonts/ibm-plex-serif.ttf'
font = lambda path, size: ImageFont.truetype(str(path), size)
draw.text((64, 42), 'Candler', fill=ink, font=font(sans, 36))
draw.line((64, 108, 1136, 108), fill=rule, width=2)
draw.text((64, 166), 'Known risk,', fill=ink, font=font(serif, 94))
draw.text((64, 272), 'in view.', fill=green, font=font(serif, 94))
draw.text((68, 418), 'WordPress + GitHub vulnerability tracking', fill=muted, font=font(sans, 30))
draw.rectangle((64, 520, 1136, 566), fill=green)
draw.text((84, 526), 'Exact versions. Known findings. Clear gaps.', fill='#fbf9f3', font=font(sans, 22))
image.save(root / 'public/images/candler-social.png', optimize=True)
print('Created public/images/candler-social.png (1200 x 630)')
