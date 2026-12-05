<div class="christmas-decoration-layer" aria-hidden="true">
    <div
        class="christmas-garland"
        data-garland-src="{{ asset('images/christmas_assets/optimized/garlands/christmas-garland-band.png') }}"
    ></div>
    <div class="christmas-lights" aria-hidden="true"><i></i><i></i><i></i><i></i></div>

    <div class="christmas-hangers">
        @foreach ([
            ['kind' => 'ornament', 'position' => 'ornament-01', 'file' => 'bulbs/ornament_01_red_tree.png', 'height' => 276],
            ['kind' => 'ornament', 'position' => 'ornament-02', 'file' => 'bulbs/ornament_02_green_floral_bow.png', 'height' => 274],
            ['kind' => 'ornament', 'position' => 'ornament-03', 'file' => 'bulbs/ornament_03_red_snowflake.png', 'height' => 276],
            ['kind' => 'ornament', 'position' => 'ornament-04', 'file' => 'bulbs/ornament_04_green_striped_bow.png', 'height' => 504],
            ['kind' => 'ornament', 'position' => 'ornament-05', 'file' => 'bulbs/ornament_05_red_green_vertical_bow.png', 'height' => 500],
            ['kind' => 'ornament', 'position' => 'ornament-06', 'file' => 'bulbs/ornament_06_candy_cane.png', 'height' => 553],
            ['kind' => 'ornament', 'position' => 'ornament-07', 'file' => 'bulbs/ornament_07_green_zigzag.png', 'height' => 374],
            ['kind' => 'ornament', 'position' => 'ornament-08', 'file' => 'bulbs/ornament_08_red_star.png', 'height' => 380],
            ['kind' => 'ornament', 'position' => 'ornament-09', 'file' => 'bulbs/ornament_01_red_tree.png', 'height' => 380],
            ['kind' => 'ornament', 'position' => 'ornament-10', 'file' => 'bulbs/ornament_02_green_floral_bow.png', 'height' => 380],
            ['kind' => 'parol', 'position' => 'parol-left', 'file' => 'parol/parol_01_red_rosette.png', 'height' => 300],
            ['kind' => 'parol', 'position' => 'parol-right', 'file' => 'parol/parol_04_sun_star.png', 'height' => 314],
        ] as $decoration)
            <div class="christmas-hanger christmas-hanger--{{ $decoration['kind'] }} christmas-hanger--{{ $decoration['position'] }}" data-christmas-swing>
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