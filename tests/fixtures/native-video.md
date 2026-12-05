# Native video fixtures

`native-video.mp4` and `native-video.webm` are original, silent, two-second
synthetic test patterns, 560×320 at 10 frames/second. They contain no third-party
footage. They were generated with FFmpeg 6.1.1 for actual browser decoding;
metadata and approval facts are never substituted for media bytes in the tests.
FFmpeg is a fixture-authoring tool, not a plugin or test-runner dependency.

Equivalent generation commands:

```sh
ffmpeg -f lavfi -i 'testsrc2=size=560x320:rate=10:duration=2' -an -map_metadata -1 -c:v libx264 -preset veryfast -crf 35 -pix_fmt yuv420p -movflags +faststart native-video.mp4
ffmpeg -f lavfi -i 'testsrc2=size=560x320:rate=10:duration=2' -an -map_metadata -1 -c:v libvpx-vp9 -deadline realtime -cpu-used 8 -b:v 120k native-video.webm
```

Encoder versions can produce different valid bytes. The committed fixture files
are the inputs; tests derive their hashes from those actual inputs and exercise
normal ingestion/publication rather than manufacturing a publication receipt.
