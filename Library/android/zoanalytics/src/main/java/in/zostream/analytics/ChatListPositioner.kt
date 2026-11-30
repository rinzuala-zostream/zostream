package `in`.zostream.analytics

import android.view.View
import android.view.ViewTreeObserver
import android.widget.ListView

/** Position a newly replaced transcript before exposing it or acknowledging visible messages. */
object ChatListPositioner {
    fun position(list: ListView, target: Int, alignTop: Boolean, isCurrent: () -> Boolean, topFraction: Float = 0f, positioned: (Boolean) -> Unit) {
        list.post {
            if (!isCurrent() || target !in 0 until list.count) return@post
            val attached = list.getChildAt(target - list.firstVisiblePosition)
            if (!alignTop && attached != null && list.lastVisiblePosition == target &&
                kotlin.math.abs(attached.bottom - (list.height - list.paddingBottom)) <= 2) {
                positioned(true)
                return@post
            }
            fun measuredRow(position: Int): View = list.adapter.getView(position, null, list).also { row ->
                row.measure(View.MeasureSpec.makeMeasureSpec((list.width - list.paddingLeft - list.paddingRight).coerceAtLeast(1), View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(0, View.MeasureSpec.UNSPECIFIED))
            }
            val row = measuredRow(target)
            // ListView ignores selection commands aimed at a disabled footer.
            // Anchor the preceding selectable row, accounting for the footer's
            // height, while still checking the actual target after layout.
            var anchor = target
            var trailingHeight = 0
            while (!alignTop && anchor > 0 && !list.adapter.isEnabled(anchor)) {
                trailingHeight += if (anchor == target) row.measuredHeight else measuredRow(anchor).measuredHeight
                anchor--
            }
            val anchorRow = if (anchor == target) row else measuredRow(anchor)
            // setSelectionFromTop already adds the ListView's top padding.
            fun offset(height: Int) = if (alignTop) ((list.height - list.paddingTop - list.paddingBottom) * topFraction.coerceIn(0f, 0.5f)).toInt()
                else list.height - list.paddingBottom - list.paddingTop - height - trailingHeight
            val listener = object : ViewTreeObserver.OnPreDrawListener {
                private var attempts = 0
                override fun onPreDraw(): Boolean {
                    if (!isCurrent()) {
                        if (list.viewTreeObserver.isAlive) list.viewTreeObserver.removeOnPreDrawListener(this)
                        return true
                    }
                    val child = list.getChildAt(target - list.firstVisiblePosition)
                    val placed = child != null && if (alignTop) {
                        child.top >= list.paddingTop - 2 && child.top < list.height - list.paddingBottom
                    } else {
                        list.lastVisiblePosition == target && kotlin.math.abs(child.bottom - (list.height - list.paddingBottom)) <= 2
                    }
                    if (!placed && ++attempts < 6) {
                        // Rich cards and tab/header layout can change height after
                        // the preview measurement. Use the attached row and current viewport.
                        if (!alignTop && child != null && list.lastVisiblePosition == target) {
                            list.scrollListBy(child.bottom - (list.height - list.paddingBottom))
                        } else {
                            val attachedAnchor = list.getChildAt(anchor - list.firstVisiblePosition)
                            list.setSelectionFromTop(anchor, offset(attachedAnchor?.height ?: anchorRow.measuredHeight))
                        }
                        return false
                    }
                    list.viewTreeObserver.removeOnPreDrawListener(this)
                    positioned(placed)
                    return true
                }
            }
            list.viewTreeObserver.addOnPreDrawListener(listener)
            list.setSelectionFromTop(anchor, offset(anchorRow.measuredHeight))
        }
    }
}
