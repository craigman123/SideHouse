<div class="christmas-decoration-layer" aria-hidden="true">
    <canvas class="christmas-snowfall"></canvas>

    <div
        class="christmas-garland"
        data-garland-src="{{ asset('images/christmas_assets/optimized/garlands/christmas-garland-band.png') }}"
    ></div>
    <div class="christmas-lights" aria-hidden="true"></div>

    <div class="christmas-hangers">
        @foreach ([
            ['kind' => 'ornament', 'file' => 'bulbs/ornament_01_red_tree.png', 'height' => 276],
            ['kind' => 'ornament', 'file' => 'bulbs/ornament_02_green_floral_bow.png', 'height' => 274],
            ['kind' => 'parol', 'file' => 'parol/parol_01_red_rosette.png', 'height' => 300],
            ['kind' => 'ornament', 'file' => 'bulbs/ornament_03_red_snowflake.png', 'height' => 276],
            ['kind' => 'parol', 'file' => 'parol/parol_02_blue_star.png', 'height' => 315],
            ['kind' => 'ornament', 'file' => 'bulbs/ornament_04_green_striped_bow.png', 'height' => 504],
            ['kind' => 'parol', 'file' => 'parol/parol_03_round_yellow.png', 'height' => 305],
            ['kind' => 'ornament', 'file' => 'bulbs/ornament_05_red_green_vertical_bow.png', 'height' => 500],
            ['kind' => 'ornament', 'file' => 'bulbs/ornament_06_candy_cane.png', 'height' => 553],
            ['kind' => 'parol', 'file' => 'parol/parol_04_sun_star.png', 'height' => 314],
            ['kind' => 'ornament', 'file' => 'bulbs/ornament_07_green_zigzag.png', 'height' => 374],
            ['kind' => 'ornament', 'file' => 'bulbs/ornament_08_red_star.png', 'height' => 380],
        ] as $decoration)
            <div class="christmas-hanger christmas-hanger--{{ $decoration['kind'] }}" data-christmas-swing>
                <img
                    src="{{ asset('images/christmas_assets/optimized/' . $decoration['file']) }}"
                    width="180"
                    height="{{ $decoration['height'] }}"
                    loading="lazy"
                    decoding="async"
                    alt=""
                    aria-hidden="true"
                >
            </div>
        @endforeach
    </div>
</div>
