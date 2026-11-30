<?php

declare(strict_types=1);

namespace PHPolygon\UI\Widget;

/**
 * A widget that creates its own children in its constructor. Serialisation
 * ({@see WidgetSerializer}) stores its properties only: the children come back
 * with the new instance and must not be added a second time.
 */
interface SelfComposedWidget {}
